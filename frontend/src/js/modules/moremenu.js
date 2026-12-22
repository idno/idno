// The "More" menu of posts, comments and profiles (templates/default/shell/moremenu.html.twig).
//
// It attaches to `details[data-idno-more-menu]`: the `summary` is the button, each `.idno-more-item` is an entry,
// an optional `.idno-more-status` is where a short message is spoken, and a link with `data-idno-copy-link` (and
// `data-copied-text`, the words to say once copied) is the "Copy link" entry. Handlers sit on the document, so a menu
// a script adds later works too.
//
// Without this script the menu is a plain <details> element and "Copy link" is a link to the address, so
// everything is still reachable. With it: the button's aria-expanded follows the menu, Escape closes it and
// puts the focus back on the button, the arrow keys, Home and End move between the items, a click outside
// closes it, and "Copy link" copies the address and says so.

const SELECTOR = 'details[data-idno-more-menu]';

// The entries of a menu, in page order
function itemsOf(menu) {
  return Array.from(menu.querySelectorAll('.idno-more-item'));
}

// The button that opens a menu
function buttonOf(menu) {
  return menu.querySelector('summary');
}

// Close a menu; `returnFocus` puts the focus back on its button
function close(menu, returnFocus) {
  if (!menu.open) {
    return;
  }
  menu.open = false;
  if (returnFocus) {
    buttonOf(menu).focus();
  }
}

// Close every open menu but `except` (which may be null)
function closeOthers(except) {
  document.querySelectorAll(SELECTOR + '[open]').forEach((menu) => {
    if (menu !== except) {
      close(menu, false);
    }
  });
}

// Show a short message in the menu's status line for two seconds (the line is a live region, so it is read aloud)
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

// Keep aria-expanded in step with the menu, and let only one menu be open. "toggle" does not bubble, so it is heard in
// the capture phase.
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

// "Copy link" copies the address (and falls back to following the link when the browser refuses). Any other click
// closes the menus it is not inside.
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

// Keyboard: Escape closes, the up and down arrows move through the entries (and open the menu), Home and End jump to the
// first and last entry.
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
