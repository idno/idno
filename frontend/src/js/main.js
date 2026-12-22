// The entry point of the theme's script: the file the build turns into the script and stylesheet the pages load.
// Each module imported below attaches to markup the templates print (its own opening comment lists the attributes
// and classes it looks for).

import '../css/main.css';
import Alpine from 'alpinejs';

// The modules are imported before Alpine.start() so the Alpine components they register (composeModal, tiptapEditor)
// exist when Alpine scans the page.
import './modules/editor.js';
import './modules/compose.js';
import './modules/interactions.js';
import './modules/mentions.js';
import './modules/moremenu.js';
import './modules/carousel.js';
import './modules/confirm.js';

// Alpine is put on window so a plugin's own script can reach it.
window.Alpine = Alpine;
Alpine.start();
