/* Small helpers for the admin panel (no inline JS, CSP friendly). */
(function () {
  'use strict';

  // Confirm dialogs: <form data-confirm="Are you sure?">
  document.addEventListener('submit', function (e) {
    var msg = e.target && e.target.getAttribute && e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // Copy buttons next to a .linkbox input
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.copy-btn') : null;
    if (!b) return;
    var box = b.parentNode.querySelector('.linkbox');
    if (!box) return;
    box.select();
    var done = function () { var t = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = t; }, 1200); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(box.value).then(done, function () { document.execCommand('copy'); done(); });
    else { document.execCommand('copy'); done(); }
  });

  // Auto refresh (live monitor)
  var r = document.querySelector('[data-refresh]');
  if (r) setTimeout(function () { location.reload(); }, (parseInt(r.getAttribute('data-refresh'), 10) || 10) * 1000);

  // Question editor: show the right section for the chosen type, add/remove options
  var qform = document.getElementById('qform');
  if (qform) {
    var sel = document.getElementById('qtype');
    var list = document.getElementById('optList');
    var show = function () {
      var t = sel.value;
      qform.querySelectorAll('.qt').forEach(function (n) { n.classList.remove('show'); });
      var map = { single: 'qt-choice', multiple: 'qt-choice', numeric: 'qt-numeric', text: 'qt-text', descriptive: 'qt-descriptive' };
      var s = qform.querySelector('.' + map[t]);
      if (s) s.classList.add('show');
      qform.querySelectorAll('.only-multi').forEach(function (n) { n.style.display = t === 'multiple' ? '' : 'none'; });
      if (t === 'single') { // only one tick allowed
        var ticked = list.querySelectorAll('.correct-box:checked');
        for (var i = 1; i < ticked.length; i++) ticked[i].checked = false;
      }
    };
    sel.addEventListener('change', show);
    show();

    list.addEventListener('change', function (e) {
      if (sel.value === 'single' && e.target.classList.contains('correct-box') && e.target.checked) {
        list.querySelectorAll('.correct-box').forEach(function (c) { if (c !== e.target) c.checked = false; });
      }
    });
    list.addEventListener('click', function (e) {
      if (!e.target.classList.contains('rm-opt')) return;
      var row = e.target.closest('.optrow');
      row.querySelector('input[type=text]').value = '';
      row.querySelector('.correct-box').checked = false;
      row.style.display = 'none';
    });
    document.getElementById('addOpt').addEventListener('click', function () {
      var i = list.querySelectorAll('.optrow').length;
      var row = document.createElement('div');
      row.className = 'optrow';
      row.innerHTML = '<input type="hidden" name="opt_id[' + i + ']" value="0">' +
        '<label class="check small-check"><input type="checkbox" name="correct[]" value="' + i + '" class="correct-box"> Correct</label>' +
        '<input type="text" name="opt_text[' + i + ']" placeholder="Option text">' +
        '<button type="button" class="btn small rm-opt">Remove</button>';
      list.appendChild(row);
      row.querySelector('input[type=text]').focus();
    });
  }
})();
