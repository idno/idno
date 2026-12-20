// The site's own "Are you sure?" box, in place of the browser's.
//
// A template asks for a confirmation the plain way: an `onclick` that calls `confirm('...')` (a Delete link drawn by
// `forms/link`, a "Revoke" or "Disconnect" button). Without this script that is the browser's own box. With it, a click
// on such a control opens a `<dialog class="idno-confirm">` with the same words and two buttons, and carries on with
// what the control does only when the answer is yes. The words of the two buttons come from the tag that loads this
// script (`data-confirm-ok`, `data-confirm-cancel`).
//
// How: the first click runs the control's own handler with a `confirm` that only takes note of the question and says
// no, so nothing happens yet; after a yes the control is clicked again with a `confirm` that says yes.

const CONTROL = '[onclick*="confirm("]';

const nativeConfirm = window.confirm;
let answered = false;
let asked = null;

// The words of the buttons, from the tag that loaded the script
function label(name, fallback) {
  const tag = document.querySelector('script[data-confirm-' + name + ']');
  return (tag && tag.getAttribute('data-confirm-' + name)) || fallback;
}

// The box, made once and used for every question
function box() {
  let dialog = document.querySelector('dialog.idno-confirm');
  if (dialog) {
    return dialog;
  }
  dialog = document.createElement('dialog');
  dialog.className = 'idno-confirm';
  dialog.setAttribute('aria-labelledby', 'idno-confirm-text');

  const text = document.createElement('p');
  text.className = 'idno-confirm-text';
  text.id = 'idno-confirm-text';

  const actions = document.createElement('form');
  actions.method = 'dialog';
  actions.className = 'idno-confirm-actions';

  const cancel = document.createElement('button');
  cancel.className = 'idno-btn idno-btn-ghost';
  cancel.value = 'cancel';
  cancel.textContent = label('cancel', 'Cancel');

  const ok = document.createElement('button');
  ok.className = 'idno-btn idno-btn-primary';
  ok.value = 'ok';
  ok.textContent = label('ok', 'OK');

  actions.append(cancel, ok);
  dialog.append(text, actions);
  document.body.append(dialog);
  return dialog;
}

// Ask the question; `yes` runs after a yes. The focus goes back to the control either way.
function ask(question, control, yes) {
  const dialog = box();
  dialog.querySelector('.idno-confirm-text').textContent = question;
  dialog.returnValue = '';
  dialog.addEventListener('close', () => {
    control.focus();
    if (dialog.returnValue === 'ok') {
      yes();
    }
  }, { once: true });
  dialog.showModal();
  dialog.querySelector('button[value="cancel"]').focus();
}

if (typeof HTMLDialogElement === 'function') {
  // Before the control's own handler: unless this is the click that follows a yes, its `confirm` only takes note
  document.addEventListener('click', (event) => {
    const control = event.target instanceof Element ? event.target.closest(CONTROL) : null;
    if (!control) {
      return;
    }
    if (answered) {
      window.confirm = () => true;
      return;
    }
    asked = null;
    window.confirm = (question) => {
      asked = { question: String(question === undefined ? '' : question), control };
      return false;
    };
  }, true);

  // After it: put the browser's `confirm` back, and ask what the handler wanted to ask
  document.addEventListener('click', () => {
    window.confirm = nativeConfirm;
    if (answered || !asked) {
      return;
    }
    const { question, control } = asked;
    asked = null;
    ask(question, control, () => {
      answered = true;
      try {
        control.click();
      } finally {
        answered = false;
        window.confirm = nativeConfirm;
      }
    });
  });
}
