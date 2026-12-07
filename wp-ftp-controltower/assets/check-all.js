(function () {
  var button = document.querySelector('[data-check-all]');
  var progress = document.querySelector('.check-progress');
  var token = document.querySelector('meta[name="csrf-token"]').content;
  var rows = Array.prototype.slice.call(document.querySelectorAll('[data-site]'));

  if (!button || rows.length === 0) {
    return;
  }

  function warn(event) {
    event.preventDefault();
    event.returnValue = '';
  }

  var loggedOut = new Error('logged out');

  function post(action, site) {
    var body = 'action=' + action + '&respond=json&csrf_token=' + encodeURIComponent(token);
    if (site !== null) {
      body += '&site=' + encodeURIComponent(site);
    }
    return fetch(window.location.pathname, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body
    }).then(function (response) {
      if (response.status === 401 || response.status === 403) {
        throw loggedOut;
      }
      return response.json().catch(function () {
        throw loggedOut;
      });
    });
  }

  function checkSite(row, failed) {
    var name = row.getAttribute('data-site');
    return post('check-site', name).then(function (data) {
      if (!data.ok) {
        failed.push(name + (data.message ? ' (' + data.message + ')' : ''));
      }
    }, function (error) {
      if (error === loggedOut) {
        throw error;
      }
      failed.push(name);
    });
  }

  function showReload() {
    var reload = document.createElement('button');
    reload.type = 'button';
    reload.textContent = 'Reload page';
    reload.addEventListener('click', function () {
      window.location.reload();
    });
    progress.parentNode.insertBefore(reload, progress.nextSibling);
  }

  button.addEventListener('click', function () {
    var failed = [];
    var accountFailed = false;
    var chain = Promise.resolve();
    button.disabled = true;
    window.addEventListener('beforeunload', warn);

    rows.forEach(function (row, index) {
      chain = chain.then(function () {
        row.setAttribute('data-checking', '');
        progress.textContent = 'Checking ' + (index + 1) + ' of ' + rows.length + ': ' + row.getAttribute('data-site');
        return checkSite(row, failed);
      }).then(function () {
        row.removeAttribute('data-checking');
      });
    });

    chain.then(function () {
      if (button.hasAttribute('data-skip-account')) {
        return;
      }
      progress.textContent = 'Checking the account';
      return post('check-account', null).then(function (data) {
        accountFailed = !data.ok;
      }, function (error) {
        if (error === loggedOut) {
          throw error;
        }
        accountFailed = true;
      });
    }).then(function () {
      window.removeEventListener('beforeunload', warn);
      if (failed.length === 0 && !accountFailed) {
        window.location.reload();
        return;
      }
      var lines = [];
      if (failed.length > 0) {
        lines.push(failed.length + (failed.length === 1 ? ' site' : ' sites') + ' could not be checked: ' + failed.join(', ') + '.');
      }
      if (accountFailed) {
        lines.push('The account could not be checked.');
      }
      progress.textContent = lines.join(' ');
      showReload();
    }, function (error) {
      window.removeEventListener('beforeunload', warn);
      rows.forEach(function (row) {
        row.removeAttribute('data-checking');
      });
      if (error !== loggedOut) {
        throw error;
      }
      progress.textContent = 'You are logged out. Reload the page and log in again.';
      showReload();
    });
  });
})();
