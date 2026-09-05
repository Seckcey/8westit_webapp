/* Milepost first-run onboarding tour.
 *
 * This file only explains and spotlights existing controls. It never clicks a
 * control, submits a product form, creates a client, creates a deployment, or
 * enrolls a computer. Its only POST is the bounded tour-state update described
 * by #mp-westy-onboarding's data-state-url contract.
 */
(function () {
  'use strict';

  var TOUR_VERSION = '1';
  var ROOT_ID = 'mp-westy-onboarding';
  var POLL_MS = 10000;
  var VALID_STATUSES = ['active', 'paused', 'skipped', 'completed'];
  var VALID_PAGES = ['onboarding', 'clients', 'deploy'];

  function durableScene(sceneId) {
    if (/^clients\./.test(sceneId)) return 'add_client';
    if (/^deploy\.(ready|windows|mac|existing|navigate)$/.test(sceneId)) return 'connect_computer';
    if (/^deploy\./.test(sceneId)) return 'create_deployment';
    if (sceneId === 'onboarding.continue') return 'create_deployment';
    if (sceneId === 'onboarding.success' || sceneId === 'onboarding.dashboard') return 'complete';
    if (sceneId === 'onboarding.wait' || sceneId === 'onboarding.poll') return 'connect_computer';
    return 'welcome';
  }

  var SCENES = {
    'onboarding.welcome': {
      title: 'Welcome to Milepost',
      description: 'I\'m Westy. I\'ll stay with you while you connect the first computer your team will manage. You stay in control of every click.',
      pose: 'westy-wave.png'
    },
    'onboarding.overview': {
      target: '[data-mp-tour="onboarding-overview"]',
      title: 'Three small steps',
      description: 'First add a client, then create a secure deployment, and finally run the installer on that client\'s computer. Milepost marks each real result as it happens.',
      pose: 'westy-heal.png',
      side: 'bottom'
    },
    'onboarding.navigate': {
      target: '[data-mp-tour="onboarding-navigate"]',
      title: 'Start with the client',
      description: 'Use this button when you are ready. Nothing is created until you choose the button and submit the client form yourself.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'onboarding.continue': {
      target: '[data-mp-tour="onboarding-navigate"]',
      title: 'Continue with the deployment',
      description: 'Your client is saved. Use this button when you are ready to create its secure computer deployment.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'clients.name': {
      target: '[data-mp-tour="clients-name"]',
      title: 'Name the client',
      description: 'Enter the business whose computers you will manage. This keeps its endpoints and work organized inside your Milepost property.',
      pose: 'westy-point.png',
      side: 'bottom'
    },
    'clients.submit': {
      target: '[data-mp-tour="clients-submit"]',
      title: 'Add the client when ready',
      description: 'Review the name, then choose this button yourself. I only point the way; I never submit forms for you.',
      pose: 'westy-approve.png',
      side: 'top'
    },
    'clients.success': {
      target: '[data-mp-tour="clients-success"]',
      title: 'Your first client is ready',
      description: 'Milepost found the saved client record. The next step is to make a secure installer for one of that client\'s computers.',
      pose: 'westy-wave.png',
      side: 'bottom'
    },
    'clients.navigate': {
      target: '[data-mp-tour="clients-navigate"]',
      title: 'Continue to Add Computers',
      description: 'Choose this link when you are ready to build the deployment. You can return to the client list at any time.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'deploy.client': {
      target: '[data-mp-tour="deploy-client"]',
      title: 'Choose the client',
      description: 'Pick the business this computer belongs to. Its computers will stay organized under that client.',
      pose: 'westy-point.png',
      side: 'bottom'
    },
    'deploy.continue': {
      target: '[data-mp-tour="deploy-continue"]',
      title: 'Continue to the system choice',
      description: 'Choose Continue after selecting the client. This step does not create a link or install anything.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'deploy.system': {
      target: '[data-mp-tour="deploy-system"]',
      title: 'Choose the computer’s system',
      description: 'Choose Windows, macOS, or Linux from the available options. Use the system on the computer you are adding.',
      pose: 'westy-point.png',
      side: 'bottom'
    },
    'deploy.options': {
      target: '[data-mp-tour="deploy-options"]',
      title: 'Optional setup details',
      description: 'You can expand these details to add a location or change the link’s expiration. The defaults are fine for your first computer.',
      pose: 'westy-heal.png',
      side: 'bottom'
    },
    'deploy.submit': {
      target: '[data-mp-tour="deploy-submit"]',
      title: 'Create the setup link',
      description: 'Choose this button yourself after reviewing the form. Milepost will then show the protected installer choices.',
      pose: 'westy-approve.png',
      side: 'top'
    },
    'deploy.ready': {
      target: '[data-mp-tour="deploy-ready"]',
      title: 'The deployment is ready',
      description: 'This is the newly prepared installer area. Keep it private: it is meant for computers that belong to this client.',
      pose: 'westy-wave.png',
      side: 'bottom'
    },
    'deploy.windows': {
      target: '[data-mp-tour="deploy-windows"]',
      title: 'Windows computers',
      description: 'Use the Windows option on the computer you want to manage. Run the signed installer and approve the normal Windows prompts.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'deploy.mac': {
      target: '[data-mp-tour="deploy-mac"]',
      title: 'Mac computers',
      description: 'For a Mac, copy the provided Terminal command and run it on that Mac. You decide when and where to run it.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'deploy.navigate': {
      target: '[data-mp-tour="deploy-navigate"]',
      title: 'Return to the setup page',
      description: 'After starting the installer, return here to watch for the computer\'s first check-in. It can take a minute or two.',
      pose: 'westy-heal.png',
      side: 'top'
    },
    'onboarding.wait': {
      target: '[data-mp-tour="onboarding-wait"]',
      title: 'Waiting for the first computer',
      description: 'The deployment exists. Milepost is now waiting for a computer using that installer to check in for the first time.',
      pose: 'westy-heal.png',
      side: 'bottom'
    },
    'onboarding.poll': {
      target: '[data-mp-tour="onboarding-poll"]',
      title: 'Milepost checks automatically',
      description: 'You can leave this page open while the installer runs. Milepost checks again without creating another deployment or sending any command.',
      pose: 'westy-point.png',
      side: 'top'
    },
    'deploy.existing': {
      target: '[data-mp-tour="deploy-existing"]',
      title: 'Your deployment is still here',
      description: 'Choose Continue setup beside an active link. You can return to the installer instructions without making another link.',
      pose: 'westy-heal.png',
      side: 'top'
    },
    'onboarding.success': {
      target: '[data-mp-tour="onboarding-success"]',
      title: 'Your first endpoint is connected',
      description: 'Milepost received a real check-in from the computer. Your first client, deployment, and endpoint are now connected.',
      pose: 'westy-approve.png',
      side: 'bottom'
    },
    'onboarding.dashboard': {
      target: '[data-mp-tour="onboarding-dashboard"]',
      title: 'Open your computer list',
      description: 'Choose this button to see the computer in Milepost. I\'ll be nearby whenever another guide is available.',
      pose: 'westy-point.png',
      side: 'top'
    }
  };

  var SEQUENCES = {
    onboardingIntro: ['onboarding.welcome', 'onboarding.overview', 'onboarding.navigate'],
    onboardingDeploy: ['onboarding.continue'],
    clientsCreate: ['clients.name', 'clients.submit'],
    clientsSuccess: ['clients.success', 'clients.navigate'],
    deployCreate: ['deploy.client', 'deploy.options', 'deploy.submit'],
    deployChooseClient: ['deploy.client', 'deploy.continue'],
    deployChooseSystem: ['deploy.system', 'deploy.options', 'deploy.submit'],
    deployReady: ['deploy.ready', 'deploy.windows', 'deploy.mac', 'deploy.navigate'],
    deployResume: ['deploy.existing', 'deploy.navigate'],
    onboardingWait: ['onboarding.wait', 'onboarding.poll'],
    onboardingSuccess: ['onboarding.success', 'onboarding.dashboard']
  };

  function isTrue(value) {
    return value === '1' || value === 'true' || value === 'yes' || value === 'on';
  }

  function validStatus(value) {
    return VALID_STATUSES.indexOf(value) >= 0 ? value : 'active';
  }

  function validPage(value) {
    return VALID_PAGES.indexOf(value) >= 0 ? value : '';
  }

  function sameOriginUrl(value) {
    if (!value) return '';
    try {
      var parsed = new URL(value, window.location.href);
      if (parsed.origin !== window.location.origin) return '';
      if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return '';
      return parsed.href;
    } catch (error) {
      return '';
    }
  }

  function readState(root) {
    return {
      page: validPage(root.dataset.page || ''),
      autostart: isTrue(root.dataset.autostart || ''),
      status: validStatus(root.dataset.status || ''),
      scene: root.dataset.scene || '',
      stateUrl: sameOriginUrl(root.dataset.stateUrl || ''),
      csrf: root.dataset.csrf || '',
      clientCreated: isTrue(root.dataset.clientCreated || ''),
      deploymentCreated: isTrue(root.dataset.deploymentCreated || ''),
      agentSeen: isTrue(root.dataset.agentSeen || ''),
      newReady: isTrue(root.dataset.newReady || ''),
      macEnabled: isTrue(root.dataset.macEnabled || ''),
      setupStep: root.dataset.setupStep || ''
    };
  }

  function sceneIdsFor(state) {
    if (state.page === 'clients') {
      return state.clientCreated ? SEQUENCES.clientsSuccess.slice() : SEQUENCES.clientsCreate.slice();
    }
    if (state.page === 'deploy') {
      if (!state.newReady && state.setupStep === '1' && !state.deploymentCreated) return SEQUENCES.deployChooseClient.slice();
      if (!state.newReady && state.setupStep === '2') return SEQUENCES.deployChooseSystem.slice();
      var deployScenes = state.newReady
        ? SEQUENCES.deployReady.slice()
        : (state.deploymentCreated
            ? SEQUENCES.deployResume.slice()
            : SEQUENCES.deployCreate.slice());
      if (!state.macEnabled) {
        deployScenes = deployScenes.filter(function (id) { return id !== 'deploy.mac'; });
      }
      return deployScenes;
    }
    if (state.page === 'onboarding') {
      if (state.agentSeen) return SEQUENCES.onboardingSuccess.slice();
      if (state.deploymentCreated) return SEQUENCES.onboardingWait.slice();
      if (state.clientCreated) return SEQUENCES.onboardingDeploy.slice();
      return SEQUENCES.onboardingIntro.slice();
    }
    return [];
  }

  function copyScene(id) {
    var source = SCENES[id];
    return {
      id: id,
      target: source.target || '',
      title: source.title,
      description: source.description,
      pose: source.pose,
      side: source.side || 'bottom',
      recovery: false
    };
  }

  function recoveryScene(id) {
    return {
      id: id,
      target: '',
      title: 'This control is not available yet',
      description: 'The page changed before I found the next control. Use Next to continue, or Pause and refresh the page. Nothing has been submitted.',
      pose: 'westy-heal.png',
      side: 'bottom',
      recovery: true
    };
  }

  function targetIsUsable(selector) {
    var element;
    try {
      element = document.querySelector(selector);
    } catch (error) {
      return false;
    }
    if (!element || element.hidden || element.getClientRects().length === 0) return false;
    if (!window.getComputedStyle) return true;
    var style = window.getComputedStyle(element);
    return style.display !== 'none' && style.visibility !== 'hidden';
  }

  function resolveScenes(ids) {
    return ids.map(function (id) {
      var scene = copyScene(id);
      if (scene.target && !targetIsUsable(scene.target)) return recoveryScene(id);
      return scene;
    });
  }

  function readFact(payload, snakeName, camelName, fallback) {
    if (!payload || typeof payload !== 'object') return fallback;
    var value;
    if (Object.prototype.hasOwnProperty.call(payload, snakeName)) value = payload[snakeName];
    else if (Object.prototype.hasOwnProperty.call(payload, camelName)) value = payload[camelName];
    else return fallback;
    if (value === true || value === 1 || value === '1' || value === 'true') return true;
    if (value === false || value === 0 || value === '0' || value === 'false') return false;
    return fallback;
  }

  function boot() {
    var root = document.getElementById(ROOT_ID);
    if (!root || root.dataset.tourReady === '1') return;
    root.dataset.tourReady = '1';

    var state = readState(root);
    var driverFactory = window.driver && window.driver.js && window.driver.js.driver;
    var activeTour = null;
    var activeScenes = [];
    var terminalStatus = null;
    var lastShownScene = '';
    var stateWrite = Promise.resolve();
    var lastWrite = '';
    var pollTimer = 0;
    var pollBusy = false;

    function persist(status, scene) {
      status = validStatus(status);
      var storedScene = durableScene(scene);
      if (!state.stateUrl || !state.csrf || !scene || !SCENES[scene]) return Promise.resolve();
      var key = status + '|' + storedScene;
      if (key === lastWrite) return stateWrite;
      lastWrite = key;

      stateWrite = stateWrite.catch(function () { return null; }).then(function () {
        var body = new URLSearchParams();
        body.set('csrf', state.csrf);
        body.set('status', status);
        body.set('scene', storedScene);
        body.set('version', TOUR_VERSION);
        return window.fetch(state.stateUrl, {
          method: 'POST',
          credentials: 'same-origin',
          cache: 'no-store',
          keepalive: true,
          headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
          },
          body: body.toString()
        }).then(function (response) {
          if (!response.ok) throw new Error('tour state was not saved');
          state.status = status;
          state.scene = storedScene;
          root.dataset.status = status;
          root.dataset.scene = storedScene;
          return null;
        });
      }).catch(function () {
        // A failed write may be retried; never cache it as the last durable state.
        if (lastWrite === key) lastWrite = '';
        // Tour-state persistence is helpful, never a reason to block setup.
        return null;
      });
      return stateWrite;
    }

    function currentScene() {
      if (!activeTour || !activeScenes.length) return null;
      var index = activeTour.getActiveIndex();
      if (typeof index !== 'number' || !activeScenes[index]) index = 0;
      return activeScenes[index] || null;
    }

    function stopWith(status) {
      var scene = currentScene();
      terminalStatus = status;
      if (scene) persist(status, scene.id);
      if (activeTour) activeTour.destroy();
    }

    function finishScene() {
      if (state.agentSeen) return 'onboarding.success';
      if (state.page === 'onboarding' && !state.clientCreated) return 'clients.name';
      if (state.page === 'onboarding' && !state.deploymentCreated) return 'deploy.client';
      if (state.page === 'clients') return 'deploy.client';
      return 'deploy.ready';
    }

    function finishTour() {
      var scene = currentScene();
      terminalStatus = state.agentSeen ? 'completed' : 'active';
      persist(terminalStatus, finishScene() || (scene && scene.id));
      if (activeTour) activeTour.destroy();
    }

    function addWesty(popover) {
      var scene = currentScene() || activeScenes[0];
      if (!scene) return;

      var guide = document.createElement('div');
      guide.className = 'mp-westy-tour-guide';
      guide.setAttribute('aria-hidden', 'true');
      var image = document.createElement('img');
      image.className = 'mp-westy-tour-image';
      image.src = 'assets/img/westy/' + scene.pose;
      image.alt = '';
      image.width = 128;
      image.height = 128;
      guide.appendChild(image);
      popover.wrapper.insertBefore(guide, popover.wrapper.firstChild);

      popover.wrapper.dataset.scene = scene.id;
      if (scene.recovery) popover.wrapper.dataset.recovery = '1';
      popover.closeButton.setAttribute('aria-label', 'Pause this walkthrough');
      popover.closeButton.setAttribute('title', 'Pause');

      var secondary = document.createElement('div');
      secondary.className = 'mp-westy-tour-secondary';

      var pause = document.createElement('button');
      pause.type = 'button';
      pause.className = 'mp-westy-tour-action mp-westy-tour-pause';
      pause.textContent = 'Pause';
      pause.addEventListener('click', function () { stopWith('paused'); });

      var skip = document.createElement('button');
      skip.type = 'button';
      skip.className = 'mp-westy-tour-action mp-westy-tour-skip';
      skip.textContent = 'Skip for now';
      skip.addEventListener('click', function () { stopWith('skipped'); });

      secondary.appendChild(pause);
      secondary.appendChild(skip);
      popover.footer.insertBefore(secondary, popover.footerButtons);

      if (scene.id !== lastShownScene) {
        lastShownScene = scene.id;
        persist('active', scene.id);
      }
    }

    function startTour() {
      if (activeTour || typeof driverFactory !== 'function') return false;
      var ids = sceneIdsFor(state);
      if (!ids.length) return false;
      activeScenes = resolveScenes(ids);
      terminalStatus = null;
      lastShownScene = '';

      var startIndex = 0;
      var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      var driverSteps = activeScenes.map(function (scene) {
        return {
          element: scene.target || undefined,
          popover: {
            title: scene.title,
            description: scene.description,
            side: scene.side
          }
        };
      });

      document.documentElement.classList.add('mp-westy-tour-active');
      activeTour = driverFactory({
        steps: driverSteps,
        animate: !reduceMotion,
        smoothScroll: !reduceMotion,
        allowClose: true,
        allowKeyboardControl: true,
        overlayClickBehavior: 'close',
        overlayOpacity: 0.65,
        disableActiveInteraction: true,
        stagePadding: 8,
        stageRadius: 12,
        popoverClass: 'mp-westy-tour-popover',
        showProgress: true,
        progressText: 'Step {{current}} of {{total}}',
        prevBtnText: 'Back',
        nextBtnText: 'Next',
        doneBtnText: 'Finish',
        onNextClick: function () {
          var index = activeTour ? activeTour.getActiveIndex() : 0;
          if (typeof index !== 'number') index = 0;
          if (index >= driverSteps.length - 1) {
            finishTour();
            return;
          }
          activeTour.moveNext();
        },
        onPrevClick: function () {
          if (activeTour) activeTour.movePrevious();
        },
        onCloseClick: function () { stopWith('paused'); },
        onPopoverRender: function (popover) { addWesty(popover); },
        onDestroyed: function () {
          if (!terminalStatus && lastShownScene) persist('paused', lastShownScene);
          activeTour = null;
          activeScenes = [];
          document.documentElement.classList.remove('mp-westy-tour-active');
        }
      });

      try {
        activeTour.drive(startIndex);
        return true;
      } catch (error) {
        try { activeTour.destroy(); } catch (destroyError) {}
        activeTour = null;
        activeScenes = [];
        document.documentElement.classList.remove('mp-westy-tour-active');
        return false;
      }
    }

    function schedulePoll(delay) {
      window.clearTimeout(pollTimer);
      pollTimer = window.setTimeout(pollStatus, delay);
    }

    function pollStatus() {
      if (state.page !== 'onboarding' || !state.deploymentCreated || state.agentSeen || !state.stateUrl) return;
      if (pollBusy || document.visibilityState === 'hidden') {
        schedulePoll(POLL_MS);
        return;
      }
      pollBusy = true;
      window.fetch(state.stateUrl, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Accept': 'application/json' }
      }).then(function (response) {
        if (!response.ok) throw new Error('tour status was not available');
        return response.json();
      }).then(function (payload) {
        var facts = payload && typeof payload.facts === 'object'
          ? payload.facts
          : (payload && typeof payload.state === 'object' ? payload.state : payload);
        state.clientCreated = readFact(facts, 'client_created', 'clientCreated', state.clientCreated);
        state.deploymentCreated = readFact(facts, 'deployment_created', 'deploymentCreated', state.deploymentCreated);
        state.newReady = readFact(facts, 'new_ready', 'newReady', state.newReady);
        state.macEnabled = readFact(facts, 'mac_enabled', 'macEnabled', state.macEnabled);
        var agentSeen = readFact(facts, 'agent_seen', 'agentSeen', state.agentSeen);
        root.dataset.clientCreated = state.clientCreated ? '1' : '0';
        root.dataset.deploymentCreated = state.deploymentCreated ? '1' : '0';
        root.dataset.newReady = state.newReady ? '1' : '0';
        root.dataset.macEnabled = state.macEnabled ? '1' : '0';
        root.dataset.agentSeen = agentSeen ? '1' : '0';

        document.dispatchEvent(new CustomEvent('milepost:onboarding-status', {
          detail: {
            clientCreated: state.clientCreated,
            deploymentCreated: state.deploymentCreated,
            agentSeen: agentSeen
          }
        }));

        if (agentSeen && !state.agentSeen) {
          state.agentSeen = true;
          terminalStatus = 'active';
          if (activeTour) activeTour.destroy();
          // The server renders the real success state from the newly observed fact.
          window.setTimeout(function () { window.location.reload(); }, reduceDelay());
        } else {
          state.agentSeen = agentSeen;
        }
      }).catch(function () {
        // Polling is additive. The server-rendered refresh/check-again path still works.
      }).finally(function () {
        pollBusy = false;
        if (!state.agentSeen) schedulePoll(POLL_MS);
      });
    }

    function reduceDelay() {
      var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      return reduced ? 0 : 250;
    }

    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible' && state.page === 'onboarding' && state.deploymentCreated && !state.agentSeen) {
        schedulePoll(0);
      }
    });

    document.addEventListener('click', function (event) {
      var replay = event.target && event.target.closest
        ? event.target.closest('[data-mp-tour-replay]')
        : null;
      if (!replay) return;
      event.preventDefault();
      state.status = 'active';
      startTour();
    });

    window.MilepostOnboardingTour = Object.freeze({
      start: startTour,
      pause: function () { if (activeTour) stopWith('paused'); },
      skip: function () { if (activeTour) stopWith('skipped'); },
      isActive: function () { return Boolean(activeTour); }
    });

    if (state.autostart) startTour();
    if (state.page === 'onboarding' && state.deploymentCreated && !state.agentSeen) schedulePoll(2500);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot, { once: true });
  } else {
    boot();
  }
})();
