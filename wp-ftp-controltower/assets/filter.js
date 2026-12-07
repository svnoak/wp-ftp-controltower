(function () {
  var count = document.querySelector('[data-filter-count]');
  var original = count ? count.textContent : '';
  var searchable = 'strong, td[data-label]:not([data-label="Name"]), .site-name, .site-problem';
  var slot = document.querySelector('[data-filter-slot]');

  if (count) {
    count.setAttribute('aria-live', 'polite');
  }

  function searchIcon() {
    var namespace = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(namespace, 'svg');
    var attributes = {
      viewBox: '0 0 24 24',
      width: '18',
      height: '18',
      fill: 'none',
      stroke: 'currentColor',
      'stroke-width': '1.75',
      'stroke-linecap': 'round',
      'stroke-linejoin': 'round',
      'aria-hidden': 'true'
    };
    Object.keys(attributes).forEach(function (name) {
      svg.setAttribute(name, attributes[name]);
    });
    var circle = document.createElementNS(namespace, 'circle');
    circle.setAttribute('cx', '11');
    circle.setAttribute('cy', '11');
    circle.setAttribute('r', '7');
    var handle = document.createElementNS(namespace, 'path');
    handle.setAttribute('d', 'M20 20l-3.5-3.5');
    svg.appendChild(circle);
    svg.appendChild(handle);
    return svg;
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-filter]'), function (list, index) {
    var id = 'filter-field-' + index;
    var wrapper = document.createElement('div');
    wrapper.className = 'filter-field';
    var label = document.createElement('label');
    label.htmlFor = id;
    label.className = 'visually-hidden';
    label.textContent = list.getAttribute('data-filter-label');
    var input = document.createElement('input');
    input.id = id;
    input.type = 'search';
    input.autocomplete = 'off';
    input.placeholder = label.textContent;
    wrapper.appendChild(label);
    wrapper.appendChild(searchIcon());
    wrapper.appendChild(input);
    slot.appendChild(wrapper);

    var card = list.closest('.card');
    var empty = document.createElement('div');
    empty.className = 'card empty-state';
    empty.hidden = true;
    var message = document.createElement('p');
    message.textContent = list.getAttribute('data-filter-empty');
    empty.appendChild(message);
    card.after(empty);

    var rows = Array.prototype.slice.call(list.children);

    input.addEventListener('input', function () {
      var query = input.value.trim().toLowerCase();
      var shown = 0;
      rows.forEach(function (row) {
        var text = Array.prototype.map.call(row.querySelectorAll(searchable), function (part) {
          return part.textContent;
        }).join(' ').toLowerCase();
        var match = text.indexOf(query) !== -1;
        row.hidden = !match;
        if (match) {
          shown++;
        }
      });
      card.hidden = shown === 0;
      empty.hidden = shown !== 0;
      if (count) {
        count.textContent = query === '' ? original : shown + ' of ' + original;
      }
    });
  });
})();
