'use strict';

(() => {
  const disclosure = document.querySelector('details.language-picker');
  const summary = disclosure.querySelector('summary');
  const options = disclosure.querySelector('ul');
  const picker = document.createElement('div');
  const trigger = document.createElement('button');

  picker.className = disclosure.className;
  trigger.type = 'button';
  trigger.append(...summary.childNodes);
  options.id = 'language-options';
  trigger.setAttribute('aria-controls', options.id);

  function setOpen(open) {
    options.hidden = !open;
    trigger.setAttribute('aria-expanded', String(open));
  }

  setOpen(disclosure.open);
  trigger.addEventListener('click', () => setOpen(options.hidden));
  picker.append(trigger, options);
  disclosure.replaceWith(picker);

  const cookieName = 'dxspider_lang';
  const choices = picker.querySelectorAll('a[data-language-page]');
  const secure = location.protocol === 'https:' ? '; Secure' : '';

  picker.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !options.hidden) {
      setOpen(false);
      trigger.focus();
    }
  });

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
