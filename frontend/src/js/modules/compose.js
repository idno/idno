// The "New post" window (templates/default/shell/compose.html.twig: the element with x-data="composeModal").
//
// The navigation's new-post button dispatches an `open-compose` event (templates/default/shell/nav.html.twig) and this
// component, listening on the window, opens the window at its list of content types. Each type in the list is a link
// to that type's own form, so choosing one leaves the page. Escape, the close button and a click outside call close().

import Alpine from 'alpinejs';

Alpine.data('composeModal', () => ({
    open: false,
    step: 'picker', // 'picker' (the list of types) or 'editor' (no markup uses it now: every type is a link)
    selectedType: null,

    // Open the window, at the list of types, whenever the page announces `open-compose`.
    init() {
        window.addEventListener('open-compose', () => {
            this.open = true;
            this.step = 'picker';
            this.selectedType = null;
        });
    },

    selectType(type) {
        this.selectedType = type;
        this.step = 'editor';
    },

    back() {
        this.step = 'picker';
        this.selectedType = null;
    },

    close() {
        this.open = false;
        this.step = 'picker';
        this.selectedType = null;
    },
}));
