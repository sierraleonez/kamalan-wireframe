{{-- Tema: harus di <head> sebelum stylesheet supaya tidak ada kilatan tema yang salah.
     Tanpa pilihan tersimpan, tema mengikuti perangkat (prefers-color-scheme). Tombol = sakelar terang/gelap. --}}
<meta name="theme-color" content="#FFFFFF" media="(prefers-color-scheme: light)" data-media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#021B3A" media="(prefers-color-scheme: dark)" data-media="(prefers-color-scheme: dark)">
<script data-navigate-once>
(function (d) {
  var K = 'kamalan-theme', r = d.documentElement, mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  function stored() { try { var v = localStorage.getItem(K); return v === 'light' || v === 'dark' ? v : null; } catch (e) { return null; } }
  // Tema yang sedang tampil: pilihan tersimpan, atau warna perangkat kalau belum memilih.
  function current() { return stored() || (mq && mq.matches ? 'dark' : 'light'); }
  function apply() {
    var t = current();
    r.dataset.theme = t;
    r.style.colorScheme = t;
    d.querySelectorAll('meta[name="theme-color"]').forEach(function (m) {
      var o = m.getAttribute('data-media') || '';
      m.setAttribute('media', o.indexOf(t) > -1 ? 'all' : 'not all');
    });
  }
  window.kamalanTheme = {
    get: current,
    set: function (t) {
      if (t !== 'light' && t !== 'dark') return;
      try { localStorage.setItem(K, t); } catch (e) {}
      apply();
    },
    toggle: function () {
      this.set(current() === 'dark' ? 'light' : 'dark');
      sync();
    }
  };
  apply();
  if (mq) {
    var follow = function () { if (!stored()) { apply(); sync(); } };
    if (mq.addEventListener) mq.addEventListener('change', follow); else if (mq.addListener) mq.addListener(follow);
  }
  // Murni JS biasa supaya jalan juga di layar Segera hadir (tanpa Alpine).
  function sync() {
    var dark = current() === 'dark', label = dark ? 'Gelap' : 'Terang', other = dark ? 'terang' : 'gelap';
    d.querySelectorAll('[data-theme-btn]').forEach(function (b) {
      b.dataset.mode = dark ? 'dark' : 'light';
      b.setAttribute('aria-checked', dark ? 'true' : 'false');
      b.setAttribute('aria-label', 'Tema gelap');
      b.title = 'Tema ' + label + '. Ketuk untuk ' + other + '.';
    });
  }
  d.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-theme-btn]')) window.kamalanTheme.toggle();
  });
  d.addEventListener('keydown', function (e) {
    if ((e.key === ' ' || e.key === 'Enter') && e.target.closest && e.target.closest('[data-theme-btn]')) { e.preventDefault(); window.kamalanTheme.toggle(); }
  });
  d.addEventListener('DOMContentLoaded', sync);
  d.addEventListener('livewire:navigating', function (e) { e.detail.onSwap(function () { apply(); sync(); }); });
  d.addEventListener('livewire:navigated', function () { apply(); sync(); });
})(document);
</script>
