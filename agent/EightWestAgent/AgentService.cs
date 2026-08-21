using System.ServiceProcess;

namespace EightWest.Agent
{
    /// <summary>Thin ServiceBase wrapper around <see cref="Worker"/>.</summary>
    public class AgentService : ServiceBase
    {
        private readonly Worker _worker = new Worker();

        public AgentService()
        {
            ServiceName = Program.ServiceName;
            CanStop = true;
            CanShutdown = true;
            AutoLog = true;
        }

        protected override void OnStart(string[] args)
        {
            RuntimeDiagnostics.Phase("service_onstart_entered");
            _worker.Start();
            RuntimeDiagnostics.Phase("service_worker_queued");
        }

        protected override void OnStop()
        {
            RuntimeDiagnostics.Phase("service_onstop_entered");
            _worker.Stop();
            RuntimeDiagnostics.Phase("service_onstop_completed");
        }

        protected override void OnShutdown()
        {
            RuntimeDiagnostics.Phase("service_onshutdown_entered");
            _worker.Stop();
            RuntimeDiagnostics.Phase("service_onshutdown_completed");
        }
    }
}
