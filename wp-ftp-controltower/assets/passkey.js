(function () {
  var message = document.getElementById('passkey-message');
  var token = document.querySelector('meta[name="csrf-token"]').content;
  var binaryPattern = /^=\?BINARY\?B\?(.*)\?=$/;

  function show(text) {
    message.textContent = text;
  }

  function toBuffer(base64) {
    var text = atob(base64);
    var bytes = new Uint8Array(text.length);
    for (var i = 0; i < text.length; i++) {
      bytes[i] = text.charCodeAt(i);
    }
    return bytes.buffer;
  }

  function toBase64(buffer) {
    var bytes = new Uint8Array(buffer);
    var text = '';
    for (var i = 0; i < bytes.length; i++) {
      text += String.fromCharCode(bytes[i]);
    }
    return btoa(text);
  }

  function decode(value) {
    if (typeof value === 'string') {
      var match = binaryPattern.exec(value);
      return match ? toBuffer(match[1]) : value;
    }
    if (Array.isArray(value)) {
      return value.map(decode);
    }
    if (value && typeof value === 'object') {
      var result = {};
      Object.keys(value).forEach(function (key) {
        result[key] = decode(value[key]);
      });
      return result;
    }
    return value;
  }

  function post(fields) {
    fields.csrf_token = token;
    return fetch(window.location.pathname, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams(fields).toString()
    }).then(function (response) {
      return response.json().catch(function () {
        throw new Error('Your session has ended. Reload the page and try again.');
      }).then(function (data) {
        if (!response.ok) {
          throw new Error(data.error || 'The request failed. Try again.');
        }
        return data;
      });
    });
  }

  function run(action, extra, ceremony, collect, done) {
    if (!window.PublicKeyCredential || !navigator.credentials) {
      show('This browser does not support passkeys. Use a current browser.');
      return;
    }
    show('');
    var fields = Object.assign({ action: action + '-options' }, extra);
    post(fields).then(function (options) {
      return ceremony(decode(options));
    }).then(function (credential) {
      return post(Object.assign({ action: action }, extra, collect(credential)));
    }).then(done || function () {
      window.location.reload();
    }).catch(function (error) {
      show(error.name === 'NotAllowedError' ? 'The passkey request was cancelled or timed out. Try again.' : error.message);
    });
  }

  function attestation(credential) {
    return {
      clientDataJSON: toBase64(credential.response.clientDataJSON),
      attestationObject: toBase64(credential.response.attestationObject)
    };
  }

  function create(options) {
    return navigator.credentials.create(options);
  }

  var registerForm = document.getElementById('register-form');
  if (registerForm) {
    registerForm.addEventListener('submit', function (event) {
      event.preventDefault();
      run('register', {
        setup_code: document.getElementById('setup-code').value,
        name: document.getElementById('admin-name').value
      }, create, attestation);
    });
  }

  var joinForm = document.getElementById('join-form');
  if (joinForm) {
    joinForm.addEventListener('submit', function (event) {
      event.preventDefault();
      run('join', { invite_code: document.getElementById('join-code').value }, create, attestation);
    });
  }

  function get(options) {
    return navigator.credentials.get(options);
  }

  function assertion(credential) {
    return {
      id: toBase64(credential.rawId),
      clientDataJSON: toBase64(credential.response.clientDataJSON),
      authenticatorData: toBase64(credential.response.authenticatorData),
      signature: toBase64(credential.response.signature)
    };
  }

  var loginForm = document.getElementById('login-form');
  if (loginForm) {
    loginForm.addEventListener('submit', function (event) {
      event.preventDefault();
      run('login', {}, get, assertion);
    });
  }

  var inviteForm = document.getElementById('invite-form');
  if (inviteForm) {
    inviteForm.addEventListener('submit', function (event) {
      event.preventDefault();
      var nameField = document.getElementById('invite-name');
      document.getElementById('invite-result').hidden = true;
      run('invite', { name: nameField.value }, get, assertion, function (data) {
        document.getElementById('invite-code').textContent = data.code;
        document.getElementById('invite-result').hidden = false;
        document.getElementById('open-invitations').hidden = true;
        show(data.note || '');
        nameField.value = '';
      });
    });
  }
})();
