(function () {
  const config = window.DocumateOnboarding;
  const card = document.getElementById('onboarding-card');
  const dim = document.getElementById('onboarding-dim');
  const spotlight = document.getElementById('onboarding-spotlight');
  if (!config || !card || !dim || !spotlight) return;

  const title = document.getElementById('onboarding-title');
  const copy = document.getElementById('onboarding-copy');
  const progress = document.getElementById('onboarding-progress-label');
  const progressFill = document.getElementById('onboarding-progress-fill');
  const backButton = document.getElementById('onboarding-back');
  const nextButton = document.getElementById('onboarding-next');
  const skipButton = document.getElementById('onboarding-skip');
  const errorMessage = document.getElementById('onboarding-error');
  const maskRect = document.getElementById('onboarding-mask-hole');
  let steps = [];
  let index = 0;
  let activeTarget = null;
  let returnFocus = null;
  let resizeTimer = 0;
  let saving = false;

  const studentSteps = [
    { key:'welcome', title:'Welcome to Documate', text:'Request school documents, follow their progress, and keep up with important school updates from one place.', target:'welcome' },
    { key:'overview', title:'Your request overview', text:'These totals give you a quick view of requests that are pending, being processed, or ready for release.', target:'overview' },
    { key:'navigation', title:'Find your way around', text:'Use the sidebar to open your dashboard, requests, forms, and account profile.', target:'navigation' },
    { key:'shortcuts', title:'Start or manage a request', text:'Use these shortcuts to request a document, generate a form, track progress, or open a confirmation slip.', target:'shortcuts' },
    { key:'recent', title:'Recent requests', text:'Your latest requests and their current statuses appear here. Open Tracker to see the full list and progress details.', target:'recent-requests' },
    { key:'announcements', title:'School announcements', text:'Check this section for current notices from the school and Registrar’s Office.', target:'announcements' },
    { key:'profile', title:'Your account and help', text:'Open Profile to manage your personal details. Use the Help button in the top bar whenever you need guidance.', target:'profile' },
    { key:'finish', title:'You’re ready to go', text:'That’s the dashboard tour. You can replay it anytime from the Help Center using “Take the tour again”.' },
  ];

  const staffSteps = [
    { key:'welcome', title:'Welcome to your dashboard', text:'This page brings together the work waiting for your team and the latest system activity.', target:'welcome' },
    { key:'overview', title:'Work at a glance', text:config.role === 'superadmin'
      ? 'Review outstanding balances, clearances that need attention, the latest balance upload, and student questions.'
      : 'Review open and overdue requests, certificates to finish, and student questions waiting for a reply.', target:'overview' },
    { key:'navigation', title:'Navigate your workspace', text:'Use the sidebar to move between requests, student support, reports, and system tools available to your role.', target:'navigation' },
    { key:'workflow', title:'Request status breakdown', text:'This section summarizes requests by status so you can see where work is concentrated.', target:'workflow' },
    { key:'queue', title:config.role === 'superadmin' ? 'Clearance queue' : 'Latest requests', text:config.role === 'superadmin'
      ? 'The oldest requests waiting for clearance are listed with each student’s balance.'
      : 'Recent student requests appear with due dates and current status. Open Document Requests to review and process them.', target:'queue' },
    { key:'profile', title:'Account and support', text:'Open Profile to manage your account. The Help button opens the support panel, and the tour can be replayed there.', target:'profile' },
    { key:'finish', title:'You’re ready to go', text:'That’s the dashboard tour. Replay it anytime from the Help Center using “Take the tour again”.' },
  ];

  function getSteps() {
    return config.role === 'student' ? studentSteps : staffSteps;
  }

  function targetFor(step) {
    if (step.key === 'navigation' && window.innerWidth < 1024) {
      return document.querySelector('[data-onboarding="mobile-navigation"]');
    }
    return step.target ? document.querySelector('[data-onboarding="' + step.target + '"]') : null;
  }

  function setSidebarFor(target) {
    const sidebar = document.getElementById('sidebar');
    if (!sidebar || window.innerWidth >= 1024) return;
    const needsSidebar = target && target.closest('#sidebar');
    const isClosed = sidebar.classList.contains('-translate-x-full');
    if (needsSidebar && isClosed && typeof window.toggleSidebar === 'function') window.toggleSidebar();
    if (!needsSidebar && !isClosed && typeof window.toggleSidebar === 'function') window.toggleSidebar();
  }

  function positionTour() {
    const step = steps[index];
    activeTarget = targetFor(step);
    setSidebarFor(activeTarget);
    if (activeTarget) {
      const rect = activeTarget.getBoundingClientRect();
      const pad = 7;
      const x = Math.max(6, rect.left - pad);
      const y = Math.max(6, rect.top - pad);
      const width = Math.min(window.innerWidth - x - 6, rect.width + pad * 2);
      const height = Math.min(window.innerHeight - y - 6, rect.height + pad * 2);
      maskRect.setAttribute('x', x);
      maskRect.setAttribute('y', y);
      maskRect.setAttribute('width', Math.max(0, width));
      maskRect.setAttribute('height', Math.max(0, height));
      spotlight.style.display = '';
      spotlight.style.left = x + 'px';
      spotlight.style.top = y + 'px';
      spotlight.style.width = width + 'px';
      spotlight.style.height = height + 'px';
    } else {
      maskRect.setAttribute('width', '0');
      maskRect.setAttribute('height', '0');
      spotlight.style.display = 'none';
    }

    const margin = 12;
    const cardWidth = Math.min(360, window.innerWidth - margin * 2);
    const cardHeight = card.offsetHeight;
    const targetRect = activeTarget ? activeTarget.getBoundingClientRect() : null;
    let top = targetRect ? targetRect.bottom + 16 : (window.innerHeight - cardHeight) / 2;
    if (targetRect && top + cardHeight > window.innerHeight - margin) {
      top = targetRect.top - cardHeight - 16;
    }
    if (top < margin || top + cardHeight > window.innerHeight - margin) {
      top = Math.max(margin, window.innerHeight - cardHeight - margin);
    }
    let left = targetRect ? targetRect.left : (window.innerWidth - cardWidth) / 2;
    left = Math.max(margin, Math.min(left, window.innerWidth - cardWidth - margin));
    card.style.left = left + 'px';
    card.style.top = top + 'px';
  }

  function showStep(nextIndex) {
    index = Math.max(0, Math.min(nextIndex, steps.length - 1));
    const step = steps[index];
    title.textContent = step.title;
    copy.textContent = step.text;
    progress.textContent = 'Step ' + (index + 1) + ' of ' + steps.length;
    progressFill.style.width = ((index + 1) / steps.length * 100) + '%';
    backButton.hidden = index === 0;
    skipButton.hidden = index === steps.length - 1;
    nextButton.textContent = index === steps.length - 1 ? 'Finish' : 'Next';
    errorMessage.hidden = true;
    const target = targetFor(step);
    if (target) target.scrollIntoView({ behavior:'smooth', block:'nearest', inline:'nearest' });
    positionTour();
    window.setTimeout(positionTour, 320);
    card.classList.remove('is-visible');
    requestAnimationFrame(() => requestAnimationFrame(() => card.classList.add('is-visible')));
  }

  async function saveStatus(action) {
    const body = new URLSearchParams({ action:action, version:String(config.version) });
    const response = await fetch(config.endpoint, { method:'POST', body:body });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.error || 'Unable to save your tour status.');
  }

  async function finish(action) {
    if (saving) return;
    saving = true;
    nextButton.disabled = true;
    skipButton.disabled = true;
    try {
      await saveStatus(action);
      closeTour();
    } catch (error) {
      errorMessage.textContent = error.message;
      errorMessage.hidden = false;
      nextButton.disabled = false;
      skipButton.disabled = false;
    } finally {
      saving = false;
    }
  }

  function startTour() {
    if (!config.isDashboard) {
      window.location.href = config.dashboardUrl + '?tour=restart';
      return;
    }
    const focusedElement = document.activeElement;
    returnFocus = focusedElement && focusedElement.closest && focusedElement.closest('#global-help-modal')
      ? document.querySelector('[data-onboarding="help"]')
      : focusedElement;
    if (window.closeModal) window.closeModal('global-help-modal');
    saving = false;
    nextButton.disabled = false;
    backButton.disabled = false;
    skipButton.disabled = false;
    steps = getSteps();
    dim.hidden = false;
    spotlight.hidden = false;
    card.hidden = false;
    showStep(0);
    nextButton.focus({ preventScroll:true });
  }

  function closeTour() {
    card.classList.remove('is-visible');
    card.hidden = true;
    dim.hidden = true;
    spotlight.hidden = true;
    if (returnFocus && typeof returnFocus.focus === 'function') returnFocus.focus({ preventScroll:true });
  }

  window.restartOnboardingTour = startTour;
  backButton.addEventListener('click', () => showStep(index - 1));
  nextButton.addEventListener('click', () => {
    if (index === steps.length - 1) finish('complete');
    else showStep(index + 1);
  });
  skipButton.addEventListener('click', () => finish('skip'));
  window.addEventListener('resize', () => {
    window.clearTimeout(resizeTimer);
    resizeTimer = window.setTimeout(positionTour, 60);
  });
  document.addEventListener('scroll', () => {
    if (!card.hidden) positionTour();
  }, true);
  document.addEventListener('keydown', (event) => {
    if (card.hidden) return;
    if (event.key === 'Tab') {
      const focusable = Array.from(card.querySelectorAll('button:not([hidden]):not(:disabled)'));
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
      return;
    }
    if (event.key === 'Escape') finish('skip');
    if (event.key === 'ArrowRight' && event.target === nextButton) nextButton.click();
    if (event.key === 'ArrowLeft' && event.target === backButton && !backButton.hidden) backButton.click();
  });

  if (config.isDashboard && (!config.completed || new URLSearchParams(window.location.search).get('tour') === 'restart')) {
    if (history.replaceState && new URLSearchParams(window.location.search).has('tour')) {
      const url = new URL(window.location.href);
      url.searchParams.delete('tour');
      history.replaceState({}, '', url);
    }
    window.addEventListener('load', () => window.setTimeout(startTour, 450), { once:true });
  }
})();