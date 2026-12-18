import '../css/main.css';
import Alpine from 'alpinejs';

// Module imports — must come BEFORE Alpine.start() so Alpine components
// (e.g. composeModal) are registered before Alpine scans the DOM.
import './modules/editor.js';
import './modules/compose.js';
import './modules/interactions.js';
import './modules/mentions.js';
import './modules/moremenu.js';
import './modules/carousel.js';

window.Alpine = Alpine;
Alpine.start();
