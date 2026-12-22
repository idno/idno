// The rich text field of a form (templates/default/forms/input/richtext.html.twig).
//
// The element with x-data="tiptapEditor(<id>)" holds the toolbar and three attributes carrying the words the
// editor shows in the page's language: data-placeholder, data-link-prompt and data-image-prompt. The editor is drawn
// into the element with the id `<id>-editor`. It starts from the textarea with the id `<id>` and copies its HTML
// back there after each edit, so the form submits what was written.

import Alpine from 'alpinejs';
import { createEditor } from './editor-core.js';

Alpine.data('tiptapEditor', (uniqueId) => {
    // The editor instance lives in this closure rather than in Alpine's
    // reactive data. Alpine wraps reactive data in a Proxy, and ProseMirror
    // rejects transactions built through one ("Applying a mismatched
    // transaction"), which breaks every toolbar command.
    let editor = null;

    return {
        // Bumped on every editor transaction so that bindings which read
        // `editor` (e.g. the toolbar's active states) re-evaluate.
        tick: 0,

        get editor() {
            void this.tick;
            return editor;
        },

        init() {
            const container = document.getElementById(`${uniqueId}-editor`);
            const textarea = document.getElementById(uniqueId);

            // The words of the editor come from the page, in the page's language (the template's data-* attributes)
            editor = createEditor(container, {
                content: textarea.value,
                placeholder: this.$root.dataset.placeholder || undefined,
                onChange: (html) => {
                    textarea.value = html;
                },
                onTransaction: () => {
                    this.tick++;
                },
            });
            this.tick++;
        },

        // The link button: take the link off when the cursor is on one, otherwise ask for an address.
        toggleLink() {
            if (this.editor.isActive('link')) {
                this.editor.chain().focus().unsetLink().run();
            } else {
                const url = prompt(this.$root.dataset.linkPrompt || 'Enter URL');
                if (url) {
                    this.editor.chain().focus().setLink({ href: url }).run();
                }
            }
        },

        // The image button: ask for an image address and put the picture in at the cursor.
        addImage() {
            const url = prompt(this.$root.dataset.imagePrompt || 'Enter image URL');
            if (url) {
                this.editor.chain().focus().setImage({ src: url }).run();
            }
        },

        // The heading menu: `value` is 'paragraph' or a heading level such as '2'.
        setHeading(value) {
            if (value === 'paragraph') {
                this.editor.chain().focus().setParagraph().run();
            } else {
                this.editor.chain().focus().toggleHeading({ level: parseInt(value) }).run();
            }
        },
    };
});
