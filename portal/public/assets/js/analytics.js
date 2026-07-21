(function () {
  "use strict";

  var ANALYTICS_SCRIPT = "https://analytics.8westventures.com/script.js";
  var WEBSITE_ID = "6ae66788-b69e-408d-962b-83c1b072eb6d";
  var PRODUCTION_HOST = "support.8westit.com";
  var pages = {
    "index.php": ["/dashboard", "Milepost Dashboard"],
    "login.php": ["/login", "Milepost Login"],
    "account.php": ["/account", "Milepost Account"],
    "work_queue.php": ["/work-queue", "Milepost Work Queue"],
    "noc.php": ["/noc", "Milepost NOC"],
    "baselines.php": ["/baselines", "Milepost Baselines"],
    "alerts.php": ["/alerts", "Milepost Alerts"],
    "patches.php": ["/updates", "Milepost Updates"],
    "software.php": ["/software", "Milepost Software"],
    "clients.php": ["/clients", "Milepost Clients"],
    "client.php": ["/client", "Milepost Client"],
    "client_report.php": ["/client-report", "Milepost Client Report"],
    "agent.php": ["/device", "Milepost Device"],
    "agent_jobs.php": ["/device/jobs", "Milepost Device Jobs"],
    "agent_live.php": ["/device/live", "Milepost Device Live"],
    "agent_timeline.php": ["/device/timeline", "Milepost Device Timeline"],
    "metrics_history.php": ["/device/metrics", "Milepost Device Metrics"],
    "remote.php": ["/remote", "Milepost Remote Access"],
    "deploy.php": ["/deploy", "Milepost Deployment"],
    "enroll-keys.php": ["/enrollment", "Milepost Enrollment"],
    "automation.php": ["/automation", "Milepost Automation"],
    "automation_review.php": ["/automation/review", "Milepost Automation Review"],
    "automation_closeout.php": ["/automation/closeout", "Milepost Automation Closeout"],
    "automation_approvals.php": ["/automation/approvals", "Milepost Automation Approvals"],
    "automation_assistant.php": ["/assistant", "Milepost Assistant"],
    "script_audit.php": ["/automation/script-audit", "Milepost Script Audit"],
    "users.php": ["/users", "Milepost Users"],
    "policies.php": ["/policies", "Milepost Policies"],
    "policy_preview.php": ["/policies/preview", "Milepost Policy Preview"],
    "audit_trail.php": ["/audit", "Milepost Audit Trail"]
  };

  function safePage(pathname) {
    var parts = pathname.split("/").filter(Boolean);
    var filename = parts.length ? parts[parts.length - 1] : "index.php";
    var page = pages[filename] || ["/other", "Milepost"];
    return { url: page[0], title: page[1] };
  }

  function allowedUrl(url) {
    if (url === "/other") return true;
    return Object.keys(pages).some(function (filename) {
      return pages[filename][0] === url;
    });
  }

  window.milepostAnalyticsBeforeSend = function (_type, payload) {
    if (!payload || payload.website !== WEBSITE_ID) return false;
    if (!allowedUrl(payload.url)) return false;
    if (payload.name || payload.data || payload.referrer) return false;

    return {
      website: WEBSITE_ID,
      hostname: PRODUCTION_HOST,
      url: payload.url,
      title: payload.title || "Milepost"
    };
  };

  function sendPageview() {
    if (!window.umami || typeof window.umami.track !== "function") return;

    var page = safePage(window.location.pathname);
    try {
      window.umami.track({
        website: WEBSITE_ID,
        hostname: PRODUCTION_HOST,
        url: page.url,
        title: page.title
      });
    } catch (_) {
      // Analytics must never affect authentication or operator workflows.
    }
  }

  function loadAnalytics() {
    if (window.location.hostname !== PRODUCTION_HOST) return;
    if (document.querySelector('script[data-website-id="' + WEBSITE_ID + '"]')) return;

    var script = document.createElement("script");
    script.async = true;
    script.src = ANALYTICS_SCRIPT;
    script.setAttribute("data-website-id", WEBSITE_ID);
    script.setAttribute("data-auto-track", "false");
    script.setAttribute("data-domains", PRODUCTION_HOST);
    script.setAttribute("data-exclude-search", "true");
    script.setAttribute("data-exclude-hash", "true");
    script.setAttribute("data-before-send", "milepostAnalyticsBeforeSend");
    script.addEventListener("load", sendPageview, { once: true });
    document.head.appendChild(script);
  }

  loadAnalytics();
})();
