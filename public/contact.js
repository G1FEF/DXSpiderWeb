'use strict';

(() => {
  const form = document.querySelector('#contact-form');
  const status = document.querySelector('#contact-status');
  const messages = JSON.parse(document.querySelector('#contact-text').textContent);
  const question = document.querySelector('#contact-question');
  const submit = form.querySelector('button[type="submit"]');
  const challenge = form.elements.namedItem('challenge');
  const answer = form.elements.namedItem('answer');

  async function loadChallenge() {
    submit.disabled = true;
    try {
      const response = await fetch(form.action, {cache: 'no-store'});
      if (!response.ok) throw new Error('Challenge unavailable');
      const data = await response.json();
      challenge.value = data.challenge;
      question.textContent = `${data.left} + ${data.right}`;
      answer.value = '';
      form.hidden = false;
      submit.disabled = false;
    } catch {
      if (!status.textContent) status.textContent = messages.contact_unavailable;
    }
  }

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    submit.disabled = true;
    try {
      const response = await fetch(form.action, {method: 'POST', body: new FormData(form)});
      const {status: result} = await response.json();
      if (result === 'sent') form.reset();
      status.textContent = messages[`contact_${result}`] ?? messages.contact_unavailable;
    } catch {
      status.textContent = messages.contact_unavailable;
    }
    await loadChallenge();
  });

  loadChallenge().then(() => {
    // The form expands after the browser first follows the fragment.
    if (location.hash === '#contact-heading') {
      document.querySelector('#contact-heading').scrollIntoView();
    }
  });
})();
