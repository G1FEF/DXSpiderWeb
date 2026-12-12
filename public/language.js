'use strict';

(() => {
  const cookieName = 'dxspider_lang';
  const choices = [...document.querySelectorAll('.language-picker a[data-language-page]')];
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
