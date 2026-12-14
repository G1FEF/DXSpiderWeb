'use strict';

(() => {
  const picker = document.querySelector('.language-picker');
  picker.querySelector('summary').addEventListener('click', event => {
    event.preventDefault();
    picker.open = !picker.open;
  });

  const cookieName = 'dxspider_lang';
  const choices = picker.querySelectorAll('a[data-language-page]');
  const secure = location.protocol === 'https:' ? '; Secure' : '';

  function remember(language) {
    try {
      document.cookie = `${cookieName}=${encodeURIComponent(language)}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`;
    } catch {
      // Language links still work when the browser restricts cookies.
    }
  }

  for (const choice of choices) {
    choice.addEventListener('click', () => remember(choice.hreflang));
  }
})();
