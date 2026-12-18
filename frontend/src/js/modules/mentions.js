/**
 * Suggests members while you type an @-mention.
 *
 * It attaches to every `textarea.mentionable` and `input.mentionable` (the comment box and the post forms). When
 * the text before the cursor ends in `@` and some letters, a list of members whose username or name contains those
 * letters appears under the field, and clicking one puts `@username` in its place. The members come from
 * `search/mentions.json`, fetched once per page. The list is kept deliberately plain: it opens under the whole
 * field rather than at the cursor, and arrow keys do not move through it (Escape closes it).
 */

let usersCache = null;

/**
 * Fetch the list of mentionable users from the server. The answer is kept, so later fields on the page reuse it.
 * A failed request gives an empty list and is tried again next time.
 *
 * @param {string} [baseUrl] – Site base URL. Left out, the page's own (`window.known.config.displayUrl`).
 * @returns {Promise<Array<{username: string, name: string, image: string}>>}
 */
async function fetchUsers(baseUrl) {
    if (usersCache) return usersCache;

    const base = baseUrl || window.known?.config?.displayUrl || '/';
    const url = new URL('search/mentions.json', base).toString();

    try {
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!res.ok) return [];
        usersCache = await res.json();
        return usersCache;
    } catch (e) {
        return [];
    }
}

/**
 * Create the dropdown element used for showing mention suggestions (one per field, added to the end of the body and
 * hidden until there is something to show).
 *
 * @returns {HTMLElement}
 */
function createDropdown() {
    const dropdown = document.createElement('div');
    dropdown.className = 'mention-dropdown';
    dropdown.style.cssText =
        'position:absolute;z-index:9999;background:#fff;border:1px solid #ccc;' +
        'border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.15);max-height:200px;' +
        'overflow-y:auto;display:none;';
    document.body.appendChild(dropdown);
    return dropdown;
}

/**
 * Find the @query that ends at the cursor: the letters, digits and underscores typed after the last `@`.
 *
 * @param {HTMLTextAreaElement|HTMLInputElement} el
 * @returns {{query: string, start: number, end: number}|null} The query in lower case and where the `@...` text
 *   begins and ends in the field, or null when the cursor is not at the end of an @-mention.
 */
function getMentionQuery(el) {
    const pos = el.selectionStart;
    const text = el.value.substring(0, pos);
    const match = text.match(/@([\w]*)$/);
    if (!match) return null;
    return {
        query: match[1].toLowerCase(),
        start: match.index,
        end: pos,
    };
}

/**
 * Attach mention autocomplete behaviour to a single element: suggestions on each keystroke, and closed on Escape
 * or when the field loses focus.
 *
 * @param {HTMLTextAreaElement|HTMLInputElement} el
 */
function attachMentions(el) {
    const dropdown = createDropdown();
    let active = false;

    function hide() {
        dropdown.style.display = 'none';
        dropdown.innerHTML = '';
        active = false;
    }

    async function show() {
        const mention = getMentionQuery(el);
        if (!mention) {
            hide();
            return;
        }

        const users = await fetchUsers();
        const filtered = users.filter((u) => {
            const q = mention.query;
            if (!q) return true; // show all when just '@' typed
            return (
                u.username.toLowerCase().includes(q) ||
                u.name.toLowerCase().includes(q)
            );
        }).slice(0, 8);

        if (filtered.length === 0) {
            hide();
            return;
        }

        dropdown.innerHTML = '';
        filtered.forEach((user) => {
            const item = document.createElement('div');
            item.style.cssText =
                'padding:6px 10px;cursor:pointer;display:flex;align-items:center;gap:8px;';
            item.innerHTML =
                `<img src="${user.image || ''}" alt="" style="width:24px;height:24px;border-radius:50%;object-fit:cover;">` +
                `<span><strong>${escapeHtml(user.name)}</strong> <small style="color:#666">@${escapeHtml(user.username)}</small></span>`;

            item.addEventListener('mousedown', (e) => {
                e.preventDefault(); // keep focus on textarea
                const before = el.value.substring(0, mention.start);
                const after = el.value.substring(mention.end);
                el.value = `${before}@${user.username} ${after}`;
                const newPos = mention.start + user.username.length + 2; // +2 for @ and space
                el.setSelectionRange(newPos, newPos);
                hide();
            });

            item.addEventListener('mouseenter', () => {
                item.style.background = '#f0f0f0';
            });
            item.addEventListener('mouseleave', () => {
                item.style.background = '';
            });

            dropdown.appendChild(item);
        });

        // Position dropdown near the element
        const rect = el.getBoundingClientRect();
        dropdown.style.left = `${rect.left + window.scrollX}px`;
        dropdown.style.top = `${rect.bottom + window.scrollY + 2}px`;
        dropdown.style.width = `${Math.min(rect.width, 320)}px`;
        dropdown.style.display = 'block';
        active = true;
    }

    el.addEventListener('input', show);
    el.addEventListener('blur', () => {
        // Small delay so mousedown on dropdown item fires first
        setTimeout(hide, 150);
    });
    el.addEventListener('keydown', (e) => {
        if (active && e.key === 'Escape') {
            hide();
        }
    });
}

// Text made safe to put inside markup built as a string
function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

/**
 * Attach mention autocomplete to every `.mentionable` field on the page that does not have it yet. It runs once the
 * page has loaded, and can be run again after a script adds a field.
 */
export function initMentions() {
    document.querySelectorAll('textarea.mentionable, input.mentionable').forEach((el) => {
        // Avoid double-binding
        if (el.dataset.mentionsBound) return;
        el.dataset.mentionsBound = '1';
        attachMentions(el);
    });
}

// Attach now, or when the page has finished loading
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMentions);
} else {
    initMentions();
}
