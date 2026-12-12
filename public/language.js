'use strict';

(() => {
  const cookieName = 'dxspider_lang';
  const choices = [...document.querySelectorAll('.language-picker a[data-language-page]')];
  const current = document.documentElement.lang;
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

  if (current !== 'en') return;

  try {
    const cookie = document.cookie.split(';').map(value => value.trim())
      .find(value => value.startsWith(`${cookieName}=`));
    if (!cookie) return;
    const preferred = decodeURIComponent(cookie.slice(cookieName.length + 1));
    if (preferred === current) return;
    const match = choices.find(choice => choice.hreflang === preferred);
    if (match) {
      const next = new URL(match.href);
      next.search = location.search;
      next.hash = location.hash;
      location.replace(next);
    }
  } catch {
    // English is the default when the cookie is absent or unreadable.
  }
})();
