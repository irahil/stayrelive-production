// Page loader: after a same-site link click or a non-search form submit,
// shows the logo and a progress line until the next page replaces this one.
// Search forms and search result pages keep their own loader.
(function () {
  var SHOW_DELAY = 150;
  var loader;
  var bar;
  var percent;
  var RING_LENGTH = 2 * Math.PI * 31;
  var showTimer;
  var stepTimer;
  var progress = 0;

  function build() {
    if (loader) {
      return;
    }
    var headerLogo = document.querySelector('header .navbar-brand-item');
    loader = document.createElement('div');
    loader.className = 'sr-page-loader';
    loader.setAttribute('role', 'status');
    loader.setAttribute('aria-label', 'Loading');
    loader.innerHTML = '<div class="sr-page-loader__content">'
      + '<img class="sr-page-loader__logo" alt="StayRelive">'
      + '<div class="sr-page-loader__ring">'
      + '<svg viewBox="0 0 72 72" aria-hidden="true">'
      + '<circle class="sr-page-loader__ring-track" cx="36" cy="36" r="31"></circle>'
      + '<circle class="sr-page-loader__ring-bar" cx="36" cy="36" r="31"></circle>'
      + '</svg>'
      + '<span class="sr-page-loader__percent">0%</span>'
      + '</div>'
      + '<p class="sr-page-loader__text"></p>'
      + '</div>';
    loader.querySelector('img').src = headerLogo ? headerLogo.src : '/sites/default/files/sr-logo.png';
    bar = loader.querySelector('.sr-page-loader__ring-bar');
    percent = loader.querySelector('.sr-page-loader__percent');
    document.body.appendChild(loader);
  }

  // The browser does not report how much of the next page has loaded, so
  // the percentage is an estimate that stops at 90%.
  function setProgress(value) {
    progress = value;
    bar.style.strokeDashoffset = String(RING_LENGTH * (1 - value));
    percent.textContent = Math.round(value * 100) + '%';
  }

  // Waits 150 ms so fast pages never flash the loader (unless told to show
  // at once), then fills quickly at first and slows as it approaches 90%.
  function start(options) {
    options = options || {};
    build();
    reset();
    loader.querySelector('.sr-page-loader__text').textContent = options.text || '';
    showTimer = setTimeout(function () {
      loader.classList.add('is-active');
      setProgress(0.1);
      stepTimer = setInterval(function () {
        setProgress(progress + (0.9 - progress) * 0.1);
      }, 200);
    }, options.immediate ? 0 : SHOW_DELAY);
  }

  // Lets other scripts, such as the search loader, use the same loader.
  window.srPageLoader = { start: start, reset: reset };

  function reset() {
    clearTimeout(showTimer);
    clearInterval(stepTimer);
    if (loader) {
      loader.classList.remove('is-active');
      setProgress(0);
    }
  }

  function isPageLink(link, event) {
    if (!link || event.defaultPrevented || event.button !== 0) {
      return false;
    }
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
      return false;
    }
    if ((link.target && link.target !== '_self') || link.hasAttribute('download')) {
      return false;
    }
    if (link.hasAttribute('data-bs-toggle') || link.closest('.pager')) {
      return false;
    }
    var href = link.getAttribute('href');
    if (!href || href.charAt(0) === '#' || /^(javascript|mailto|tel|whatsapp):/i.test(href)) {
      return false;
    }
    var url = new URL(link.href, window.location.href);
    if (url.origin !== window.location.origin || /\.(pdf|jpe?g|png|webp|zip|csv|xlsx?)$/i.test(url.pathname)) {
      return false;
    }
    // Same page with only a different anchor does not load a new page.
    return !(url.pathname === window.location.pathname && url.search === window.location.search && url.hash);
  }

  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return;
  }

  document.addEventListener('click', function (event) {
    var link = event.target.closest ? event.target.closest('a[href]') : null;
    if (isPageLink(link, event)) {
      start();
    }
  });

  document.addEventListener('submit', function (event) {
    var form = event.target;
    // Validation scripts may cancel the submit after this listener runs.
    setTimeout(function () {
      if (!event.defaultPrevented && !form.classList.contains('sr-search-form') && !form.hasAttribute('data-drupal-ajax') && form.target !== '_blank') {
        start();
      }
    }, 0);
  });

  // A page restored with the back button never reloads, so hide the loader.
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) {
      reset();
    }
  });
})();
