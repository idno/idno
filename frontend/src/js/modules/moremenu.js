// The "More" menu of posts, comments and profiles (templates/default/shell/moremenu.html.twig).
//
// Without this script the menu is a plain <details> element and "Copy link" is a link to the address, so
// everything is still reachable. With it: the button's aria-expanded follows the menu, Escape closes it and
// puts the focus back on the button, the arrow keys, Home and End move between the items, a click outside
// closes it, and "Copy link" copies the address and says so.

const SELECTOR = 'details[data-idno-more-menu]';

function itemsOf(menu) {
  return Array.from(menu.querySelectorAll('.idno-more-item'));
}

function buttonOf(menu) {
  return menu.querySelector('summary');
}

function close(menu, returnFocus) {
  if (!menu.open) {
    return;
  }
  menu.open = false;
  if (returnFocus) {
    buttonOf(menu).focus();
  }
}

function closeOthers(except) {
  document.querySelectorAll(SELECTOR + '[open]').forEach((menu) => {
    if (menu !== except) {
      close(menu, false);
    }
  });
}

function say(menu, text) {
  const status = menu.querySelector('.idno-more-status');
  if (!status) {
    return;
  }
  status.textContent = text;
  window.setTimeout(() => {
    status.textContent = '';
  }, 2000);
}

// An item a plugin drew without a role is still a menu item
function prepare(root) {
  root.querySelectorAll(SELECTOR + ' .idno-more-item:not([role])').forEach((item) => {
    item.setAttribute('role', 'menuitem');
  });
}

prepare(document);

// "toggle" does not bubble: it is heard in the capture phase
document.addEventListener('toggle', (event) => {
  const menu = event.target;
  if (!menu.matches || !menu.matches(SELECTOR)) {
    return;
  }
  buttonOf(menu).setAttribute('aria-expanded', menu.open ? 'true' : 'false');
  if (menu.open) {
    closeOthers(menu);
  }
}, true);

document.addEventListener('click', (event) => {
  const target = event.target instanceof Element ? event.target : null;
  const link = target ? target.closest('[data-idno-copy-link]') : null;
  if (link && navigator.clipboard && navigator.clipboard.writeText) {
    const menu = link.closest(SELECTOR);
    event.preventDefault();
    navigator.clipboard.writeText(link.href).then(() => {
      close(menu, true);
      say(menu, link.getAttribute('data-copied-text') || link.href);
    }, () => {
      window.location.href = link.href;
    });
    return;
  }
  closeOthers(target ? target.closest(SELECTOR) : null);
});

document.addEventListener('keydown', (event) => {
  const target = event.target instanceof Element ? event.target : null;
  const menu = target ? target.closest(SELECTOR) : null;
  if (!menu) {
    return;
  }
  const list = itemsOf(menu);
  const index = list.indexOf(document.activeElement);
  if (event.key === 'Escape') {
    if (menu.open) {
      event.preventDefault();
      close(menu, true);
    }
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    if (!list.length) {
      return;
    }
    event.preventDefault();
    menu.open = true;
    const step = event.key === 'ArrowDown' ? 1 : -1;
    list[(index + step + list.length) % list.length].focus();
  } else if (event.key === 'Home' && index !== -1) {
    event.preventDefault();
    list[0].focus();
  } else if (event.key === 'End' && index !== -1) {
    event.preventDefault();
    list[list.length - 1].focus();
  } else if (event.key === 'Tab' && menu.open && index !== -1) {
    // Tabbing out of the list closes it, as a menu does
    close(menu, false);
  }
});
