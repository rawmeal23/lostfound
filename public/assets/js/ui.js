/* Small visual touch: sections fade in.
   Nothing here is needed for the site to work. */
(function () {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduce || !('IntersectionObserver' in window)) { return; }

  // Fade-in for the sections under the page title.
  var targets = document.querySelectorAll('main section .container > *, .matches');
  var seen = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (entry.isIntersecting) {
        entry.target.classList.add('is-visible');
        seen.unobserve(entry.target);
      }
    });
  }, { threshold: 0, rootMargin: '0px 0px -40px 0px' });
  targets.forEach(function (el) {
    el.classList.add('js-reveal');
    seen.observe(el);
  });
})();
