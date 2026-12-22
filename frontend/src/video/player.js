/*
 * Plays the videos of the Video plugin that come as a stream (a video in a Bluesky post). The markup is made by the
 * server from checked values; this script only reads what it finds on the element and holds no address of its own.
 *
 * Bluesky serves HLS. A browser that plays HLS by itself (Safari, phones) needs nothing from this script. Any other is
 * given hls.js (built into this file, so nothing is loaded from another site). The list of what the video is made of
 * is read at once; the video itself is not fetched until a visitor presses play. If the stream cannot be played, the
 * picture is shown, linked to the video on its own service.
 */
import Hls from 'hls.js/dist/hls.light.mjs';

const HLS_TYPE = 'application/vnd.apple.mpegurl';

function setShape(video) {
    const ratio = parseFloat(video.dataset.ratio || '');
    const frame = video.closest('.idno-video-player');
    if (frame && ratio > 0 && ratio < 10) {
        frame.style.aspectRatio = String(ratio);
    }
}

function showLink(video) {
    if (!video.parentNode) {
        return;
    }
    const link = document.createElement('a');
    link.className = 'idno-video-fallback';
    link.href = video.dataset.link || '#';
    link.rel = 'noopener';
    link.title = video.title;
    if (video.poster) {
        const picture = document.createElement('img');
        picture.src = video.poster;
        picture.alt = '';
        link.appendChild(picture);
    }
    const play = document.createElement('span');
    play.className = 'idno-video-play';
    play.textContent = '▶';
    link.appendChild(play);
    video.parentNode.replaceChild(link, video);
}

function attach(video) {
    setShape(video);
    if (video.canPlayType(HLS_TYPE)) {
        return;
    }
    const stream = video.getAttribute('src');
    if (!stream || !Hls.isSupported()) {
        showLink(video);
        return;
    }
    const hls = new Hls({ autoStartLoad: false });
    let started = false;
    hls.on(Hls.Events.ERROR, (event, data) => {
        if (data && data.fatal) {
            hls.destroy();
            showLink(video);
        }
    });
    video.addEventListener('play', () => {
        if (!started) {
            started = true;
            hls.startLoad();
        }
    });
    video.removeAttribute('src');
    hls.loadSource(stream);
    hls.attachMedia(video);
}

function start() {
    document.querySelectorAll('video[data-idno-hls]').forEach(attach);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
} else {
    start();
}
