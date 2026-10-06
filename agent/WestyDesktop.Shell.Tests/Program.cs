using System;
using System.IO;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.Desktop;

internal static class Program
{
    private static int checks;
    private static void Check(bool value,string label) { if(!value)throw new Exception(label);checks++; }
    public sealed class Fixture { public ShellStage[] plan { get;set; } public string script { get;set; } }
    private static ShellCommand Command(string script,ShellStage[] plan=null) => new ShellCommand {
        action_id=Guid.NewGuid().ToString("N"),run_id=Guid.NewGuid().ToString("N"),session_id=Guid.NewGuid().ToString("N"),
        mode=plan==null?"script":"inspect",plan=plan,script=script,fingerprint=DesktopContract.Hash(script),effect="Synthetic test only",
        policy_version=1,timeout_seconds=30,output_limit=16384,expires_at=DesktopContract.Now+120,approval_required=plan==null };
    private static async Task<int> Main(string[] args)
    {
        var policy=ShellPolicy.Load();var json=new JavaScriptSerializer();
        if(args.Length<1)throw new Exception("PHP compiler fixture path required");
        foreach(var fixture in json.Deserialize<Fixture[]>(File.ReadAllText(args[0]))) {
            Check(policy.Compile(fixture.plan)==fixture.script,"PHP and Windows compiler agree byte for byte");
            var command=Command(fixture.script,fixture.plan);policy.Validate(command,DesktopContract.Now);
            command.script+="; throw 'injected'";command.fingerprint=DesktopContract.Hash(command.script);
            try { policy.Validate(command,DesktopContract.Now);Check(false,"modified inspection accepted"); } catch(InvalidOperationException) { checks++; }
        }
        var arbitrary=Command("'synthetic'");arbitrary.approval_required=false;
        var unicode=ShellPolicy.Scrub(new string('x',16380)+"😀😀");
        Check(System.Text.Encoding.UTF8.GetByteCount(unicode)<=16384&&!char.IsHighSurrogate(unicode.Last()),"UTF-8 truncation retains whole characters");
        try { policy.Validate(arbitrary,DesktopContract.Now);Check(false,"arbitrary script auto-approved"); } catch(InvalidOperationException) { checks++; }
        try { policy.Compile(new[] { new ShellStage { command="Get-Service",parameters=new[] { new ShellParameter { name="Name",values=new[] { "x’; Stop-Process -Name *; ‘" } } } } });Check(false,"smart quote accepted"); } catch(InvalidOperationException) { checks++; }
        var root=Path.Combine(Path.GetTempPath(),"westy-shell-test-"+Guid.NewGuid().ToString("N"));Directory.CreateDirectory(root);
        try {
            var journal=new ShellJournal(Path.Combine(root,"journal"));var claim=Command("'journal'");
            Check(journal.Claim(claim)&&!journal.Claim(claim),"durable journal rejects duplicate");
            Check(!new ShellJournal(Path.Combine(root,"journal")).Claim(claim),"restart cannot replay command");
            Check(!File.ReadAllText(Directory.GetFiles(Path.Combine(root,"journal"))[0]).Contains("journal"),"journal stores no script");
            if(args.Contains("--execute")) {
                var executor=new ShellExecutor(policy);
                var diagnostic=json.Deserialize<Fixture[]>(File.ReadAllText(args[0]))[0];
                var observed=await executor.Execute(Command(diagnostic.script,diagnostic.plan),CancellationToken.None);
                Check(observed.state=="completed"&&observed.exit_code==0&&observed.stdout.Contains("WorkingSet64"),"actual compiled diagnostic runs with expected bounded fields: "+json.Serialize(observed));
                var result=await executor.Execute(Command("'synthetic output'; [Console]::Error.WriteLine('synthetic stderr')"),CancellationToken.None);
                Check(result.state=="completed"&&result.exit_code==0&&result.stdout.Contains("synthetic output")&&result.stderr.Contains("synthetic stderr"),"actual streams and exit code");
                result=await executor.Execute(Command("throw 'expected failure'"),CancellationToken.None);
                Check(result.state=="completed"&&result.exit_code!=0&&result.stderr.Contains("expected failure"),"actual error is not success");
                result=await executor.Execute(Command("'x' * 50000; [Console]::Error.WriteLine('y' * 50000)"),CancellationToken.None);
                Check(result.truncated&&result.stdout.Length<=16384&&result.stderr.Length<=16384,"both streams drain under bounded output");
                using(var cancel=new CancellationTokenSource(700)) {
                    result=await executor.Execute(Command("Start-Sleep -Seconds 20; 'must not finish'"),cancel.Token);
                    Check(result.state=="unknown"&&result.duration_ms<5000&&!result.stdout.Contains("must not finish"),"Stop interrupts real process");
                }
                result=await executor.Execute(Command("Start-Sleep -Seconds 45; 'must not finish'"),CancellationToken.None);
                Check(result.state=="unknown"&&result.duration_ms>=29000&&result.duration_ms<40000&&!result.stdout.Contains("must not finish"),"real deadline bounds execution");
                // The child inherits the job; parent exit must kill it before it can write.
                var marker=Path.Combine(root,"escaped.txt");var script="Start-Sleep -Seconds 3; [IO.File]::WriteAllText('"+marker.Replace("'","''")+"','escaped')";
                var encoded=Convert.ToBase64String(System.Text.Encoding.Unicode.GetBytes(script));
                result=await executor.Execute(Command("Start-Process powershell.exe -ArgumentList '-NoProfile -NonInteractive -EncodedCommand "+encoded+"'; 'parent complete'"),CancellationToken.None);
                await Task.Delay(3500);Check(!File.Exists(marker),"child cannot outlive parent job");
            }
        } finally { Directory.Delete(root,true); }
        Console.WriteLine("Westy shell: "+checks+" checks passed");return 0;
    }
}
