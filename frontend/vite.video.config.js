import { defineConfig } from 'vite';
import { resolve } from 'path';

// Builds the Video plugin's player (the HLS player for a video in a Bluesky post, with hls.js inside) into the plugin's own
// js/ directory: IdnoPlugins/Video/js/video-player.min.js. outDir is the plugin's directory, so it is never emptied.
export default defineConfig({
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
