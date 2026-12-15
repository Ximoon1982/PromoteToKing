(() => {
  'use strict';
  // The token never becomes a query parameter or an OAuth return parameter.
  const key = 'p2k.pra.verify.v1';
  const query = new URLSearchParams(location.search);
  const match = /^#verify=([a-f0-9]{64})$/.exec(location.hash);
  const login = document.getElementById('praVerificationLogin');
  const field = document.getElementById('praVerificationCode');
  const submit = document.getElementById('praConfirmVerification');
  const notice = document.getElementById('praVerificationNotice');
  const landing = query.get('verify') === '1';
  if (!landing && !match) return;
  const clear = () => { try { sessionStorage.removeItem(key); } catch (_) {} };
  const cleanFragment = () => {
    if (match) history.replaceState(null, '', location.pathname + location.search);
  };
  if (login) {
    // Carry a token across explicit OAuth login in this tab only, for at most 10 minutes.
    // No storage or token transmission on a mere link scan; never forward the fragment.
    if (match) {
      clear();
      login.addEventListener('click', () => {
        try {
          sessionStorage.setItem(key, JSON.stringify({token:match[1],until:Date.now()+600000}));
        } catch (_) {
          // Browser storage unavailable: reopen the original email after signing in.
        }
        cleanFragment();
      });
    }
    return;
  }
  let token = match ? match[1] : '';
  if (!token && landing && query.get('oauth_result') === 'success') {
    try {
      const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
      if (saved && Number.isFinite(saved.until) && saved.until > Date.now()
          && typeof saved.token === 'string' && /^[a-f0-9]{64}$/.test(saved.token)) token = saved.token;
    } catch (_) {}
  }
  clear();
  cleanFragment();
  if (!token || !field || !submit || !field.form || field.form !== submit.form) {
    if (notice) notice.textContent = 'This link cannot be used with the current account, or has already been used or expired. Sign in with the account that requested it, then reopen the email.';
    return;
  }
  field.value = token;
  if (notice) notice.textContent = 'Verifying your email address…';
  // Native same-origin POST preserves CSRF, the submitter action and server validation.
  // Never perform verification on a GET or in an unauthenticated page.
  if (typeof field.form.requestSubmit === 'function') field.form.requestSubmit(submit);
  else submit.click();
})();
