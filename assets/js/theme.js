(function () {
  const STORAGE_KEY = 'qb_theme';
  const root = document.documentElement;

  function readTheme() {
    try {
      const saved = window.localStorage.getItem(STORAGE_KEY);
      return saved === 'light' || saved === 'dark' ? saved : 'dark';
    } catch (error) {
      console.warn('Could not read the saved theme preference.', error);
      return 'dark';
    }
  }

  function applyTheme(theme) {
    root.dataset.theme = theme;
    const meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.content = theme === 'light' ? '#f4f7fb' : '#090a0f';
  }

  function updateToggleButtons() {
    document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
      const nextTheme = root.dataset.theme === 'dark' ? 'light' : 'dark';
      button.textContent = nextTheme === 'light' ? 'Light mode' : 'Dark mode';
      button.setAttribute('aria-label', 'Switch to ' + nextTheme + ' mode');
    });
  }

  applyTheme(readTheme());

  window.QBTheme = {
    current: function () {
      return root.dataset.theme;
    },
    set: function (theme) {
      if (theme !== 'light' && theme !== 'dark') {
        throw new Error('Theme must be "light" or "dark".');
      }

      applyTheme(theme);
      try {
        window.localStorage.setItem(STORAGE_KEY, theme);
      } catch (error) {
        console.warn('Could not save the theme preference.', error);
      }
      return theme;
    },
    toggle: function () {
      return this.set(this.current() === 'dark' ? 'light' : 'dark');
    },
  };

  document.addEventListener('DOMContentLoaded', updateToggleButtons);
  document.addEventListener('click', function (event) {
    const button = event.target.closest('[data-theme-toggle]');
    if (!button) return;
    window.QBTheme.toggle();
    updateToggleButtons();
  });
})();
