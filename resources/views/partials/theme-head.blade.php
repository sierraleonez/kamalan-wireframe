{{-- Tema: harus di <head> sebelum stylesheet supaya tidak ada kilatan tema yang salah. "Ikuti perangkat" = tanpa atribut. --}}
<meta name="theme-color" content="#FFFFFF" media="(prefers-color-scheme: light)" data-media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#021B3A" media="(prefers-color-scheme: dark)" data-media="(prefers-color-scheme: dark)">
<script data-navigate-once>
(function (d) {
  var K = 'kamalan-theme', r = d.documentElement;
  function apply(t) {
    var on = t === 'light' || t === 'dark';
    if (on) r.dataset.theme = t; else delete r.dataset.theme;
    d.querySelectorAll('meta[name="theme-color"]').forEach(function (m) {
      var o = m.getAttribute('data-media') || '';
      m.setAttribute('media', on ? (o.indexOf(t) > -1 ? 'all' : 'not all') : o);
    });
  }
  function get() { try { var v = localStorage.getItem(K); return v === 'light' || v === 'dark' ? v : 'auto'; } catch (e) { return 'auto'; } }
  window.kamalanTheme = {
    get: get,
    set: function (t) {
      try { if (t === 'light' || t === 'dark') localStorage.setItem(K, t); else localStorage.removeItem(K); } catch (e) {}
      apply(t);
    }
  };
  apply(get());
  // Tombol tema: siklus Ikuti perangkat -> Terang -> Gelap. Murni JS biasa supaya jalan juga di layar Segera hadir.
  var NAMES = { auto: 'ikuti perangkat', light: 'terang', dark: 'gelap' }, NEXT = { auto: 'light', light: 'dark', dark: 'auto' };
  function sync() {
    var m = get();
    d.querySelectorAll('[data-theme-btn]').forEach(function (b) {
      b.dataset.mode = m;
      b.setAttribute('aria-label', 'Tema: ' + NAMES[m]);
      b.title = 'Tema: ' + NAMES[m] + '. Ketuk untuk memilih ' + NAMES[NEXT[m]] + '.';
    });
  }
  d.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-theme-btn]')) { window.kamalanTheme.set(NEXT[get()]); sync(); }
  });
  d.addEventListener('DOMContentLoaded', sync);
  d.addEventListener('livewire:navigating', function (e) { e.detail.onSwap(function () { apply(get()); sync(); }); });
  d.addEventListener('livewire:navigated', function () { apply(get()); sync(); });
})(document);
</script>
