import { defineConfig } from 'vite';
import { resolve } from 'path';
import { copyFileSync } from 'fs';

// Builds the Video plugin's player (the HLS player for a video in a Bluesky post, with hls.js inside) into the plugin's own
// js/ directory: IdnoPlugins/Video/js/video-player.min.js. outDir is the plugin's directory, so it is never emptied.
// The player carries hls.js, which is Apache-2.0 licensed: its licence text ships beside the bundle, written again by every build.
const hlsLicence = {
  name: 'idno-hls-licence',
  closeBundle() {
    copyFileSync(resolve(__dirname, 'node_modules/hls.js/LICENSE'), resolve(__dirname, '../IdnoPlugins/Video/js/video-player.min.js.LICENSE.txt'));
  },
};

export default defineConfig({
  plugins: [hlsLicence],
  build: {
    outDir: '../IdnoPlugins/Video',
    emptyOutDir: false,
    lib: {
      entry: resolve(__dirname, 'src/video/player.js'),
      name: 'IdnoVideoPlayer',
      formats: ['iife'],
      fileName: () => 'js/video-player.min.js',
    },
    minify: 'terser',
    sourcemap: false,
  },
});
