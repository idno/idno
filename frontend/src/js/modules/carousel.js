// A row of pictures to move through one at a time (`[data-carousel]`: a photo post with several pictures).
//
// Without this script the row scrolls sideways and stops on each picture, so every picture is still reachable by
// touch, wheel, scrollbar and keyboard. With it: previous and next buttons, the arrow keys move a whole picture, and
// a line says which picture is shown.

// Turn one `[data-carousel]` into a working carousel. Its parts: `[data-carousel-track]` (the scrolling row, with a
// picture in each child), `[data-carousel-previous]` and `[data-carousel-next]` (buttons, hidden until this runs) and
// `[data-carousel-count]` (the line saying which picture is shown, hidden until this runs). A carousel missing any part,
// or holding fewer than two pictures, is left as it is.
function setUp(carousel) {
  const track = carousel.querySelector('[data-carousel-track]');
  const previous = carousel.querySelector('[data-carousel-previous]');
  const next = carousel.querySelector('[data-carousel-next]');
  const count = carousel.querySelector('[data-carousel-count]');
  const slides = track ? Array.from(track.children) : [];
  if (slides.length < 2 || !previous || !next || !count) {
    return;
  }
  // The sentence is written for picture 8 of 9: each number is put where its stand-in is
  const label = count.getAttribute('data-carousel-label') || '';
  let current = -1;

  // The position of the picture the row is showing now, counted from 0
  function shown() {
    const width = Math.max(1, track.clientWidth);
    return Math.min(slides.length - 1, Math.max(0, Math.round(Math.abs(track.scrollLeft) / width)));
  }

  // Hide the button that has nowhere to go and write the "Picture 3 of 9" line, when the picture has changed
  function update() {
    const index = shown();
    if (index === current) {
      return;
    }
    current = index;
    previous.hidden = index === 0;
    next.hidden = index === slides.length - 1;
    count.textContent = label.replace(/[89]/g, (digit) => String(digit === '8' ? index + 1 : slides.length));
  }

  // Scroll to a picture (without animation when the visitor asks for less motion)
  function go(index) {
    const target = slides[Math.min(slides.length - 1, Math.max(0, index))];
    const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    track.scrollTo({ left: target.offsetLeft, behavior: calm ? 'auto' : 'smooth' });
  }

  previous.addEventListener('click', () => go(shown() - 1));
  next.addEventListener('click', () => go(shown() + 1));
  track.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      go(shown() + (event.key === 'ArrowRight' ? 1 : -1));
    }
  });
  track.addEventListener('scroll', update, { passive: true });
  window.addEventListener('resize', () => {
    current = -1;
    update();
  });

  carousel.classList.add('is-enhanced');
  count.hidden = false;
  update();
}

// The carousels are on the page once it has loaded
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-carousel]').forEach(setUp);
});
