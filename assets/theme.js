/*
 * Theme bootstrap + toggle. Loaded synchronously in <head> so a saved light
 * theme is applied before the first paint (no dark flash). The shared nav
 * renders the toggle button; the choice is stored in localStorage.
 */
(() => {
  'use strict';

  const KEY = 'tgapp-theme';
  const root = document.documentElement;

  let stored = null;
  try {
    stored = localStorage.getItem(KEY);
  } catch (err) {
    stored = null;
  }
  if (stored === 'light' || stored === 'dark') {
    root.setAttribute('data-theme', stored);
  }

  const isLight = () => root.getAttribute('data-theme') === 'light';

  function applyToggleState() {
    const light = isLight();
    const label = light ? 'Switch to dark mode' : 'Switch to light mode';
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      btn.setAttribute('aria-label', label);
      btn.setAttribute('title', label);
      const sun = btn.querySelector('[data-theme-icon="sun"]');
      const moon = btn.querySelector('[data-theme-icon="moon"]');
      if (sun) sun.toggleAttribute('hidden', light);
      if (moon) moon.toggleAttribute('hidden', !light);
      const text = btn.querySelector('[data-theme-label]');
      if (text) text.textContent = light ? 'Dark' : 'Light';
    });
  }

  function toggleTheme() {
    const next = isLight() ? 'dark' : 'light';
    root.setAttribute('data-theme', next);
    try {
      localStorage.setItem(KEY, next);
    } catch (err) {
      /* Private mode / storage disabled: the toggle still works this visit. */
    }
    applyToggleState();
  }

  applyToggleState();
  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      btn.addEventListener('click', toggleTheme);
    });
    applyToggleState();
  });
})();
