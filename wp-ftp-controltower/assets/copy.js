(function () {
  if (!navigator.clipboard) {
    return;
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-copy]'), function (target) {
    var code = target.querySelector('code');
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'primary';
    button.textContent = 'Copy';
    var status = document.createElement('span');
    status.setAttribute('role', 'status');
    var timer;

    function show(message) {
      status.textContent = message;
      status.className = message === 'Copied' ? 'visually-hidden' : 'copy-failed';
    }

    button.addEventListener('click', function () {
      clearTimeout(timer);
      navigator.clipboard.writeText(code.textContent).then(function () {
        button.textContent = 'Copied';
        show('Copied');
        timer = setTimeout(function () {
          button.textContent = 'Copy';
          show('');
        }, 2000);
      }, function () {
        button.textContent = 'Copy';
        show('Copy failed. Select the text and copy it by hand.');
      });
    });

    code.after(button, status);
  });
})();
