// Applies the saved theme before the page paints (loaded as a classic script in <head>,
// so there is no light-then-dark flash). Values: "light", "dark", or absent = follow the system.
(function () {
  try {
    var t = localStorage.getItem('rookery.theme');
    if (t === 'light' || t === 'dark') document.documentElement.setAttribute('data-theme', t);
  } catch (e) { /* storage blocked: follow the system */ }
})();

// The person's own top bar color (v0.6.11), also before the first paint: the account setting is
// remembered on this device ("rookery.topbar") and app.js keeps that copy up to date.
// Keys match Users::TOPBAR_COLORS; the same hex values are in app.css (white text, at least 6.5:1).
(function () {
  var COLORS = { navy: '#0e3a5c', teal: '#0f5e66', green: '#1b6b4a', purple: '#5b2a86',
    berry: '#8e2a5e', red: '#9c2a22', brown: '#8a4b0f', slate: '#3c4752' };
  function color(key) {
    if (!Object.prototype.hasOwnProperty.call(COLORS, key)) key = 'navy';
    if (key === 'navy') document.documentElement.removeAttribute('data-topbar');
    else document.documentElement.setAttribute('data-topbar', key);
    var meta = document.querySelector('meta[name="theme-color"]'); // the phone's status bar
    if (meta) meta.setAttribute('content', COLORS[key]);
  }
  window.rookeryTopbar = { color: color };
  try {
    var saved = JSON.parse(localStorage.getItem('rookery.topbar') || 'null');
    if (saved && typeof saved.color === 'string') color(saved.color);
  } catch (e) { /* storage blocked or unreadable: the original navy */ }
})();
