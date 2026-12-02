using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Threading;
using System.Xml;
using EightWest.Endpoint;

namespace EightWest.Agent
{
    public static class Updater
    {
        private static readonly TimeSpan BackoffWindow = TimeSpan.FromHours(6);
        private static readonly TimeSpan VerifyBackoffBase = TimeSpan.FromMinutes(5);
        public static readonly TimeSpan StallGrace = TimeSpan.FromMinutes(30);

        public static void MaybeUpdate(Dictionary<string, object> directive, Config cfg, AgentState state) => MaybeUpdate(directive, cfg, state, false);

        public static void MaybeUpdate(Dictionary<string, object> directive, Config cfg, AgentState state, bool restartsHeld)
        {
            try
            {
                if (state == null || cfg == null) return;
                if (state.ActiveUpdateSession == null) state.ActiveUpdateSession = new UpdateSession(new Operations(cfg, state));
                state.ActiveUpdateSession.Answer(Offer(directive, cfg), restartsHeld);
            }
            catch (Exception ex) { Log.Warn("The agent could not read the update offer. " + ex.GetType().Name); }
        }

        internal static UpdateOffer Offer(Dictionary<string,object> directive, Config cfg)
        {
            if (!cfg.AutoUpdateEnabledFlag || directive == null) return null;
            string Field(string name) => directive.TryGetValue(name, out var value) ? value as string : null;
            var target = Field("target_version");
            if (!UpdateGuards.IsVersionUpgrade(Worker.Version, target)) return null;
            var result = new UpdateOffer { Target = target, Key = target, Directive = directive };
            if (!directive.TryGetValue("package", out var value) || !(value is Dictionary<string,object> package))
            { result.MissingPackage = true; return result; }
            var url = Field("url");
            string sha = Field("sha256");
            var catalog = package.TryGetValue("catalog_sha256", out var hash) ? hash as string : null;
            result.Invalid = !UpdateGuards.IsAllowedUpdateUrl(url, cfg.PortalUrl) || sha?.Length != 64 || catalog?.Length != 64;
            if (!result.Invalid) result.Key = target + "/" + sha + "/" + catalog;
            return result;
        }

        internal sealed class Operations : IUpdateOperations
        {
            private readonly AgentState state;
            private readonly Config cfg;
            private readonly Func<bool> enabled;
            private readonly HashSet<string> missing = new HashSet<string>(StringComparer.Ordinal);
            private DateTime nextSweep;
            private bool previousPending;

            internal Operations(Config cfg, AgentState state, Func<bool> enabled = null)
            {
                this.cfg = cfg;
                this.state = state;
                this.enabled = enabled ?? (() => Config.Load().AutoUpdateEnabledFlag);
            }

            public bool Enabled() => enabled();

            public void Maintain(string current)
            {
                previousPending = Reconcile(state);
                var day = DateTime.UtcNow.Date;
                if (day < nextSweep) return;
                nextSweep = day.AddDays(1);
                try { PackageCache.Daily(state, current); }
                catch (Exception ex) { Log.Warn("The installer cache could not be checked. " + ex.GetType().Name); }
            }

            public bool Allowed(UpdateOffer offer)
            {
                var target = offer.Target;
                if (offer.MissingPackage)
                {
                    if (missing.Add(target)) Log.Info("Update " + target + " has no package and was skipped.");
                    return false;
                }
                if (previousPending || state.ShouldSkipUpdateForBackoff(target, BackoffWindow)
                    || state.ShouldSkipUpdateForVerifyBackoff(target, VerifyBackoffBase, BackoffWindow)) return false;
                try
                {
                    if (offer.Invalid) throw new InvalidDataException();
                    if (WindowsPackageUpdate.Core(offer.Directive))
                        offer.Modules = WindowsPackageUpdate.CoreModules(offer.Directive, cfg.PortalUrl);
                    else if (!WindowsPackageUpdate.IsValid(offer.Directive, cfg.PortalUrl)) throw new InvalidDataException();
                    return true;
                }
                catch (Exception)
                {
                    state.ActiveModuleFetcher?.SetPending(Array.Empty<ModulePin>());
                    state.RecordVerifyFailure(target);
                    return false;
                }
            }

            public bool ModulesReady(UpdateOffer offer)
            {
                var modules = state.ActiveModuleFetcher;
                modules?.SetPending(offer.Modules ?? Array.Empty<ModulePin>());
                return offer.Modules == null || (modules != null && modules.Ready(offer.Modules));
            }

            public string Prepare(UpdateOffer offer, CancellationToken stop, Action<string> created) =>
                WindowsPackageUpdate.Prepare(offer.Directive, cfg.PortalUrl, state.AuthToken, stop, created);
            public bool Enter() => JobRunner.ExecGate.Wait(0);
            public void Leave() => JobRunner.ExecGate.Release();
            public void Verify(UpdateOffer offer, string msi, Action launch) => WindowsPackageUpdate.WithVerifiedMedia(offer.Directive, msi, launch);
            public bool RestartsHeld() => state.HasPendingTokenSave();
            public void Record(UpdateOffer offer, string directory)
            {
                state.RecordUpdateAttempt(offer.Target, directory);
                state.ResetVerifyFailure();
            }
            public bool RunTask(string msi)
            {
                if (SystemTask.TryRegisterAndRun(SystemTask.Update, BuildUpgradeTaskXml(msi), out var error))
                { Log.Info("The installer task started."); return true; }
                Log.Warn("The installer task could not start. " + error);
                // Keep a submitted or uncertain task's source. A known failure to register
                // has no consumer. The recorded launch wait applies in both cases.
                var info = SystemTask.Query(SystemTask.Update);
                bool ours = info.Exists && !info.Running && MatchesTask(msi);
                if (!info.Running && (!ours || info.LastRunUtc < AttemptTime(state)))
                {
                    return ours && !SystemTask.TryDelete(SystemTask.Update);
                }
                return true;
            }
            public void CleanUnstarted(string directory)
            {
                Delete(directory);
                state.FinishUpdate(false);
            }
            public void Failed(string target) => state.RecordVerifyFailure(target);
            public void Delete(string directory) => PackageCache.DeleteAttempt(directory);
        }

        public static string BuildUpgradeTaskXml(string msi)
        {
            PackageCache.RequireMediaPath(msi);
            return SystemTask.Definition("msiexec.exe", "/i \"" + msi + "\" /qn /norestart");
        }

        private static DateTime AttemptTime(AgentState state) => DateTime.ParseExact(state.LastUpdateAttemptAtUtc, "o",
            CultureInfo.InvariantCulture, DateTimeStyles.RoundtripKind);

        private static bool MatchesTask(string msi)
        {
            var xml = new XmlDocument { XmlResolver = null };
            xml.LoadXml(SystemTask.ReadDefinition(SystemTask.Update));
            var actions = xml.GetElementsByTagName("Actions", "http://schemas.microsoft.com/windows/2004/02/mit/task");
            var exec = actions.Count == 1 && actions[0].ChildNodes.Count == 1 ? actions[0].FirstChild as XmlElement : null;
            return exec?.LocalName == "Exec" && string.Equals(exec["Command"]?.InnerText,
                Path.Combine(Environment.SystemDirectory, "msiexec.exe"), StringComparison.OrdinalIgnoreCase)
                && exec["Arguments"]?.InnerText == "/i \"" + msi + "\" /qn /norestart";
        }

        internal static bool HasFinishedResult(TaskInfo info, bool matches, DateTime attempted) =>
            matches && info.Exists && !info.Running && info.LastRunUtc >= attempted && info.LastResult != 0x41303;

        private static bool Reconcile(AgentState state)
        {
            var dir = state.LaunchedUpdateDirectory;
            if (string.IsNullOrEmpty(dir)) return false;
            var msi = Path.Combine(dir, "download.msi");
            PackageCache.RequireMediaPath(msi);
            var info = SystemTask.Query(SystemTask.Update);
            if (info.Running) return true;
            var target = state.LastUpdateAttemptVersion;
            var when = AttemptTime(state);
            var receipt = CompanionUpdateResult.ReadLatest(target, state.LastUpdateAttemptAtUtc);
            var ours = info.Exists && MatchesTask(msi);
            if (HasFinishedResult(info, ours, when))
            {
                if (!CompanionUpdateResult.Write(target, state.LastUpdateAttemptAtUtc, info.LastResult)) return true;
                receipt = CompanionUpdateResult.Parse(info.LastResult.ToString(CultureInfo.InvariantCulture));
                if (!SystemTask.TryDelete(SystemTask.Update)) return true;
            }
            if (receipt.Code.HasValue && Version.TryParse(target, out var version) && Version.Parse(Worker.Version) >= version)
                state.FinishUpdate(true);
            else if (receipt.State == CompanionUpdateResult.Status.Failed)
            {
                PackageCache.DeleteAttempt(dir);
                state.FinishUpdate(false);
            }
            else if (DateTime.UtcNow - when >= TimeSpan.FromDays(1))
                state.FinishUpdate(false); // The daily sweep still preserves the installed source.
            // An idle task cannot consume another package. The launch wait still belongs to its target.
            return false;
        }

        public static int? UpdateStallState(string currentVersion, string attemptVersion,
                                            string attemptAtUtc, DateTime nowUtc, TimeSpan grace)
        {
            if (string.IsNullOrEmpty(attemptVersion)) return null;
            if (!UpdateGuards.IsVersionUpgrade(currentVersion, attemptVersion)) return 0;
            if (!DateTime.TryParse(attemptAtUtc, CultureInfo.InvariantCulture, DateTimeStyles.RoundtripKind, out var at)) return null;
            return (nowUtc - at.ToUniversalTime()) >= grace ? 1 : 0;
        }
    }
}
