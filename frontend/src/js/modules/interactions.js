/**
 * Likes, comments and form tokens, without leaving the page.
 *
 * It attaches to:
 *   - `.interactions .annotate-icon a.stars-toggle` (the classic theme's like star): its `data-form-id` names the
 *     form that is posted to `annotation/post` with type=like, and the star icon and count are updated from the answer.
 *   - `form[action$="annotation/post"]` that holds `input[name=type][value=reply]` (the comment form): posted with
 *     fetch, then the page reloads to show the new comment.
 *   - `.ctrl-enter-submit` (a textarea): Ctrl+Enter or Cmd+Enter submits its form.
 *   - `.known-security-token` (printed by the form token template inside a form): every five minutes the form's
 *     `__bTk` and `__bTs` fields are replaced with a fresh token from `service/security/csrftoken/`, so a form left
 *     open for a long time still submits.
 *
 * It reads the site's address from `window.known.config.displayUrl`, which the page's script block sets
 * (templates/default/js/idno.html.twig). The exported functions send the requests and can be used by other scripts.
 */

/**
 * Fetch a fresh form token from the server.
 *
 * @param {string} [pageUrl] – The action address the token is for (a form's `__bTa` value). Left out, the token
 *   is the session's own.
 * @returns {Promise<{token: string, time: number}>}
 */
export async function getCSRFToken(pageUrl) {
    const base = (window.known?.config?.displayUrl) || '/';
    const url = new URL('service/security/csrftoken/', base);
    if (pageUrl) {
        url.searchParams.set('url', pageUrl);
    }

    const res = await fetch(url.toString(), {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) throw new Error(`CSRF token request failed: ${res.status}`);
    return res.json();
}

/**
 * Like or unlike an object by posting its like form (fields type, object, __bTk and __bTs) to `annotation/post`.
 *
 * @param {HTMLFormElement} form – The hidden form the like link belongs to.
 * @returns {Promise<{number: number, text: string}>} The new count of likes and the words to show for it.
 */
export async function toggleStar(form) {
    const actionUrl = form.getAttribute('action');
    const formData = new FormData(form);

    const res = await fetch(actionUrl, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) throw new Error(`Star toggle failed: ${res.status}`);
    return res.json();
}

/**
 * Post a comment on an object.
 *
 * @param {HTMLFormElement} form – The comment form (its action is `annotation/post`).
 * @returns {Promise<Response>}
 */
export async function postComment(form) {
    const actionUrl = form.getAttribute('action');
    const formData = new FormData(form);

    const res = await fetch(actionUrl, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) throw new Error(`Comment post failed: ${res.status}`);
    return res;
}

/**
 * Delete a comment or like by posting its delete form (its action is the object's `annotation/delete` address).
 *
 * @param {HTMLFormElement} form – The delete form.
 * @returns {Promise<Response>}
 */
export async function deleteAnnotation(form) {
    const actionUrl = form.getAttribute('action');
    const formData = new FormData(form);

    const res = await fetch(actionUrl, {
        method: 'POST',
        body: formData,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) throw new Error(`Annotation delete failed: ${res.status}`);
    return res;
}

/**
 * Replace the token in every form on the page that carries a `.known-security-token` marker. A form whose token
 * cannot be fetched keeps the one it has.
 */
export async function refreshTokens() {
    const tokenEls = document.querySelectorAll('.known-security-token');
    for (const el of tokenEls) {
        const form = el.closest('form');
        if (!form) continue;
        const actionInput = form.querySelector('input[name=__bTa]');
        const actionUrl = actionInput ? actionInput.value : undefined;
        try {
            const { token, time } = await getCSRFToken(actionUrl);
            const tkInput = form.querySelector('input[name=__bTk]');
            const tsInput = form.querySelector('input[name=__bTs]');
            if (tkInput) tkInput.value = token;
            if (tsInput) tsInput.value = time;
        } catch (e) {
            // silently ignore token refresh failures
        }
    }
}

// -----------------------------------------------------------------------
// Attaching to the page, once it has loaded
// -----------------------------------------------------------------------

// The like star: submitting its form posts in the background and flips the star between outline (`far`) and solid
// (`fas`), then shows the count the server answers with.
function bindStarToggles() {
    document.querySelectorAll('.interactions .annotate-icon a.stars-toggle').forEach((link) => {
        const formId = link.getAttribute('data-form-id');
        if (!formId) return;
        const form = document.getElementById(formId);
        if (!form) return;

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const data = await toggleStar(form);
                // Flip the star icon
                const star = link.querySelector('i.fa');
                if (star) {
                    if (star.classList.contains('fa-star') && star.classList.contains('far')) {
                        star.classList.remove('far');
                        star.classList.add('fas');
                    } else {
                        star.classList.remove('fas');
                        star.classList.add('far');
                    }
                }
                // Show the new count
                const starText = link.closest('span.annotate-icon')?.querySelector('a.stars');
                if (starText && data.text) {
                    starText.textContent = data.text;
                }
            } catch (err) {
                console.error('Star toggle error:', err);
            }
        });
    });
}

// The comment form: posts in the background, then reloads the page so the comment shows in its place.
function bindCommentForms() {
    document.querySelectorAll('form[action$="annotation/post"]').forEach((form) => {
        // Only bind forms that have type=reply (comment forms, not star forms)
        const typeInput = form.querySelector('input[name=type][value=reply]');
        if (!typeInput) return;

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await postComment(form);
                // On success reload to show the new comment
                window.location.reload();
            } catch (err) {
                console.error('Comment post error:', err);
            }
        });
    });
}

// Ctrl+Enter (Cmd+Enter on a Mac) in a `.ctrl-enter-submit` field submits the form around it.
function bindCtrlEnterSubmit() {
    document.querySelectorAll('.ctrl-enter-submit').forEach((el) => {
        el.addEventListener('keypress', (event) => {
            const keyCode = event.which || event.keyCode;
            if ((keyCode === 10 || keyCode === 13) && (event.ctrlKey || event.metaKey)) {
                const form = el.closest('form');
                if (form) {
                    form.requestSubmit();
                }
            }
        });
    });
}

/**
 * Attach the handlers above to the page. It runs once the page has loaded. Run it again after a script adds a
 * like link or comment form to the page; a form that already has a handler would get a second one.
 */
export function initInteractions() {
    bindStarToggles();
    bindCommentForms();
    bindCtrlEnterSubmit();
}

// Attach now, or when the page has finished loading
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initInteractions);
} else {
    initInteractions();
}

// Every five minutes, give the forms on the page fresh tokens
setInterval(refreshTokens, 300000);
