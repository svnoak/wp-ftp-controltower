(function () {
  // Show the newest lines first: each log box starts scrolled to the bottom.
  Array.prototype.forEach.call(document.querySelectorAll('pre.log'), function (box) {
    box.scrollTop = box.scrollHeight;
  });
})();
