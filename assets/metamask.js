(function () {
  async function run(button) {
    const errorEl = document.querySelector('[data-metamask-error]');
    const setError = function (message) {
      if (errorEl) errorEl.textContent = message;
    };
    setError('');
    const eth = window.ethereum;
    if (!eth || typeof eth.request !== 'function') {
      setError('MetaMask is not installed in this browser.');
      return;
    }
    const mode = button.dataset.mode === 'link' ? 'link' : 'login';
    const nonceUrl = button.dataset.nonceUrl || '';
    const callbackUrl = button.dataset.callbackUrl || '';
    const csrf = button.dataset.csrf || '';
    const label = button.textContent;
    button.disabled = true;
    button.textContent = 'Check MetaMask…';
    try {
      const accounts = await eth.request({ method: 'eth_requestAccounts' });
      const address = Array.isArray(accounts) ? String(accounts[0] || '') : '';
      if (!address) {
        throw new Error('MetaMask did not return an account.');
      }
      const url = nonceUrl + (nonceUrl.indexOf('?') === -1 ? '?' : '&')
        + 'mode=' + encodeURIComponent(mode) + '&address=' + encodeURIComponent(address);
      const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      });
      let payload = {};
      try {
        payload = await response.json();
      } catch (e) {
        payload = {};
      }
      if (!response.ok) {
        throw new Error(payload && payload.error ? payload.error : 'Could not get a sign-in message from the server.');
      }
      const message = String(payload.message || '');
      if (!message) {
        throw new Error('The server did not return a message to sign.');
      }
      const signature = await eth.request({ method: 'personal_sign', params: [message, address] });
      if (!signature) {
        throw new Error('MetaMask did not return a signature.');
      }
      const form = document.createElement('form');
      form.method = 'post';
      form.action = callbackUrl;
      const fields = { _csrf: csrf, mode: mode, address: address, signature: String(signature) };
      Object.keys(fields).forEach(function (name) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = fields[name];
        form.appendChild(input);
      });
      document.body.appendChild(form);
      form.submit();
    } catch (err) {
      if (err && err.code === 4001) {
        setError('Signature request was rejected in MetaMask.');
      } else {
        setError(err && err.message ? String(err.message) : 'MetaMask sign-in failed.');
      }
      button.disabled = false;
      button.textContent = label;
    }
  }
  document.addEventListener('click', function (event) {
    const target = event.target instanceof Element ? event.target : null;
    const button = target ? target.closest('[data-metamask-button]') : null;
    if (!button) return;
    event.preventDefault();
    run(button);
  });
})();
