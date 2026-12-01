(function () {
  var header = document.querySelector('.site-header');
  var toggle = document.querySelector('.nav-toggle');
  var cluster = document.querySelector('.cluster');

  function onScroll() {
    if (!header) return;
    header.classList.toggle('is-scrolled', window.scrollY > 6);
  }

  onScroll();
  window.addEventListener('scroll', onScroll, { passive: true });

  if (toggle && cluster) {
    toggle.addEventListener('click', function () {
      var open = cluster.classList.toggle('is-open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    if (cluster && cluster.classList.contains('is-open')) {
      cluster.classList.remove('is-open');
      if (toggle) {
        toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
      }
    }
  });

  var sel = document.getElementById('lang-switch');
  if (sel) {
    sel.addEventListener('change', function () {
      var next = sel.value;
      var page = sel.dataset.page || 'home';
      document.cookie = 'syntra_lang=' + encodeURIComponent(next) + ';path=/;max-age=' + (365 * 86400) + ';SameSite=Lax';
      var base = (document.body && document.body.dataset.previewBase) || '';
      var slugs = {
        home: '',
        product: 'products/',
        offer: 'portfolio/',
        about: 'community/',
        'sign-up': 'signup/',
      };
      var slug = Object.prototype.hasOwnProperty.call(slugs, page) ? slugs[page] : page + '/';
      if (next === 'en') {
        window.location.href = base + '/' + slug;
      } else {
        window.location.href = base + '/' + next + '/' + slug;
      }
    });
  }
})();
