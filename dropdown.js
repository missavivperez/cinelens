/* ===== Custom dropdowns =====
   Replaces every <select> on the page with a styled list.
   The real <select> stays in the page (hidden), so the rest of the code keeps working. */
(function () {
  var chev = '<svg width="12" height="8" viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M1 1.5l5 5 5-5"/></svg>';
  var n = 0;
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function closeAll(except) {
    document.querySelectorAll('.cs.open').forEach(function (c) {
      if (c !== except) { c.classList.remove('open', 'up'); c.querySelector('.cs-btn').setAttribute('aria-expanded', 'false'); }
    });
  }

  function build(sel) {
    if (sel.dataset.cs) return;
    sel.dataset.cs = '1';

    var w = document.createElement('div');
    w.className = 'cs' + (sel.style.width === 'auto' ? ' inl' : '');
    sel.parentNode.insertBefore(w, sel);
    w.appendChild(sel);
    sel.classList.add('cs-native');
    sel.tabIndex = -1;
    sel.setAttribute('aria-hidden', 'true');

    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'cs-btn';
    b.setAttribute('aria-haspopup', 'listbox');
    b.setAttribute('aria-expanded', 'false');
    var l = document.createElement('ul');
    l.className = 'cs-list';
    l.setAttribute('role', 'listbox');
    l.id = 'cs' + (++n);
    b.setAttribute('aria-controls', l.id);
    w.appendChild(b);
    w.appendChild(l);

    var act = -1;
    function opts() { return Array.prototype.slice.call(sel.options); }

    function paint() {
      var o = opts(), cur = o[sel.selectedIndex];
      b.innerHTML = '<span>' + esc(cur ? cur.text : '') + '</span>' + chev;
      l.innerHTML = o.map(function (x, i) {
        return '<li role="option" data-i="' + i + '" aria-selected="' + (i === sel.selectedIndex) + '"' + (x.disabled ? ' aria-disabled="true"' : '') + '>' + esc(x.text) + '</li>';
      }).join('');
    }
    function mark() {
      l.querySelectorAll('li').forEach(function (li, i) {
        li.classList.toggle('act', i === act);
        if (i === act) li.scrollIntoView({ block: 'nearest' });
      });
    }
    function open() {
      closeAll(w);
      paint();
      w.classList.remove('up');
      w.classList.add('open');
      b.setAttribute('aria-expanded', 'true');
      var r = w.getBoundingClientRect(), h = l.offsetHeight;   // open the list upwards when there is no room below
      if (r.bottom + h + 12 > window.innerHeight && r.top > h + 12) w.classList.add('up');
      act = sel.selectedIndex;
      mark();
    }
    function close() {
      w.classList.remove('open', 'up');
      b.setAttribute('aria-expanded', 'false');
    }
    function pick(i) {
      var o = opts()[i];
      if (!o || o.disabled) return;
      if (sel.selectedIndex !== i) {
        sel.selectedIndex = i;
        sel.dispatchEvent(new Event('change', { bubbles: true }));   // runs the page's own onchange code
      }
      paint();
      close();
      b.focus();
    }

    b.addEventListener('click', function () { w.classList.contains('open') ? close() : open(); });
    l.addEventListener('click', function (e) { var li = e.target.closest('li'); if (li) pick(+li.dataset.i); });
    l.addEventListener('mousemove', function (e) {
      var li = e.target.closest('li');
      if (li && +li.dataset.i !== act) { act = +li.dataset.i; mark(); }
    });
    b.addEventListener('keydown', function (e) {
      var o = opts(), isOpen = w.classList.contains('open');
      if (e.key === 'Escape' && isOpen) { e.stopPropagation(); close(); return; }
      if (e.key === 'Tab') { close(); return; }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (!isOpen) { open(); return; }
        act = Math.max(0, Math.min(o.length - 1, act + (e.key === 'ArrowDown' ? 1 : -1)));
        mark();
        return;
      }
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        if (isOpen && act >= 0) pick(act); else open();
        return;
      }
      if (e.key.length === 1) {   // typing a letter jumps to the next matching option
        var k = e.key.toLowerCase();
        var i = o.findIndex(function (x, j) { return j > sel.selectedIndex && x.text.toLowerCase().indexOf(k) === 0; });
        if (i < 0) i = o.findIndex(function (x) { return x.text.toLowerCase().indexOf(k) === 0; });
        if (i >= 0) pick(i);
      }
    });
    sel.addEventListener('change', paint);   // keeps the button text right if other code changes the value
    paint();
  }

  function run(root) {
    if (root.querySelectorAll) root.querySelectorAll('select:not([data-cs])').forEach(build);
  }
  document.addEventListener('click', function (e) { if (!e.target.closest('.cs')) closeAll(); });
  // the site re-draws its pages often, so watch for new dropdowns and style them as they appear
  new MutationObserver(function (list) {
    list.forEach(function (m) {
      m.addedNodes.forEach(function (node) {
        if (node.nodeType !== 1) return;
        if (node.matches && node.matches('select')) build(node); else run(node);
      });
    });
  }).observe(document.body, { childList: true, subtree: true });
  run(document);
})();
