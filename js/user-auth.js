(() => {
  const TOKEN_KEY = 'neighborcare_user_token';
  const token = () => sessionStorage.getItem(TOKEN_KEY);

  // Attach the current tab's token to every same-origin API request.
  const originalFetch = window.fetch.bind(window);
  window.fetch = (input, init = {}) => {
    const url = typeof input === 'string' ? input : input.url;
    const isBackend = /\/backend\//i.test(url || '');
    const currentToken = token();

    if (!isBackend || !currentToken) {
      return originalFetch(input, init);
    }

    const headers = new Headers(init.headers || (typeof input !== 'string' ? input.headers : undefined));
    headers.set('X-User-Token', currentToken);

    return originalFetch(input, {
      ...init,
      headers,
      credentials: 'same-origin'
    }).then(response => {
      if (response.status === 401 || response.status === 403) {
        // Do not clear the token for a public-profile request or other pages
        // that may legitimately make an unauthenticated call.
        const path = window.location.pathname;
        if (/\/pages\/user-/i.test(path) && !/user-login\.html$/i.test(path)) {
          sessionStorage.removeItem(TOKEN_KEY);
          window.location.href = new URL('user-login.html', window.location.href).href;
        }
      }
      return response;
    });
  };

  // User logout is deliberately tab-local.
  document.addEventListener('click', event => {
    const control = event.target.closest('[data-user-logout]');
    if (!control) return;
    event.preventDefault();
    sessionStorage.removeItem(TOKEN_KEY);
    window.location.replace(new URL('user-login.html', window.location.href).href);
  });
})();
