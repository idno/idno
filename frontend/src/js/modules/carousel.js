// A row of pictures to move through one at a time (`[data-carousel]`: a photo post with several pictures).
//
// Without this script the row scrolls sideways and stops on each picture, so every picture is still reachable by
// touch, wheel, scrollbar and keyboard. With it: previous and next buttons, the arrow keys move a whole picture, a row
// of dots shows where you are (choose a dot to go to its picture), and a line for screen readers says which picture is shown.

// Turn one `[data-carousel]` into a working carousel. Its parts: `[data-carousel-track]` (the scrolling row, with a
// picture in each child), `[data-carousel-previous]` and `[data-carousel-next]` (buttons, hidden until this runs) and
// `[data-carousel-count]` (the line saying which picture is shown, read by screen readers only, hidden until this runs)
// and, when the template has one, `[data-carousel-dots]` (a button for each picture, hidden until this runs). A carousel
// missing a button, the row or the line, or holding fewer than two pictures, is left as it is.
const MOST_DOTS = 5; // a row with more pictures than this shows only the dots near the current one

function setUp(carousel) {
  const track = carousel.querySelector('[data-carousel-track]');
  const previous = carousel.querySelector('[data-carousel-previous]');
  const next = carousel.querySelector('[data-carousel-next]');
  const count = carousel.querySelector('[data-carousel-count]');
  const dotRow = carousel.querySelector('[data-carousel-dots]');
  const dots = dotRow ? Array.from(dotRow.children) : [];
  const slides = track ? Array.from(track.children) : [];
  if (slides.length < 2 || !previous || !next || !count) {
    return;
  }
  // The sentence is written for picture 8 of 9: each number is put where its stand-in is
  const label = count.getAttribute('data-carousel-label') || '';
  let current = -1;
  let chosen = null; // the picture a dot was chosen for, while the row is still on its way there

  // "Picture 3 of 9" for a position counted from 0
  function sentence(index) {
    return label.replace(/[89]/g, (digit) => String(digit === '8' ? index + 1 : slides.length));
  }

  // The position of the picture the row is showing now, counted from 0
  function shown() {
    const width = Math.max(1, track.clientWidth);
    return Math.min(slides.length - 1, Math.max(0, Math.round(Math.abs(track.scrollLeft) / width)));
  }

  // Mark the dot of the picture shown. A long row keeps only the dots near it: the two beside it full size, the next
  // ones smaller, the rest out of sight, so the row stays short however many pictures there are.
  function mark(index) {
    dots.forEach((dot, position) => {
      const distance = Math.abs(position - index);
      const long = dots.length > MOST_DOTS;
      dot.classList.toggle('is-current', distance === 0);
      if (distance === 0) {
        dot.setAttribute('aria-current', 'true');
      } else {
        dot.removeAttribute('aria-current');
      }
      dot.classList.toggle('is-small', long && distance === 2);
      dot.classList.toggle('is-smaller', long && distance === 3);
      dot.hidden = long && distance > 3;
    });
  }

  // Hide the button that has nowhere to go, move the dot and write the "Picture 3 of 9" line, when the picture has changed
  function update() {
    if (chosen !== null && shown() !== chosen) {
      return; // passing the pictures in between: the chosen dot stays marked
    }
    chosen = null;
    const index = shown();
    if (index === current) {
      return;
    }
    current = index;
    previous.hidden = index === 0;
    next.hidden = index === slides.length - 1;
    mark(index);
    count.textContent = sentence(index);
  }

  // Scroll to a picture (without animation when the visitor asks for less motion)
  function go(index) {
    const target = slides[Math.min(slides.length - 1, Math.max(0, index))];
    const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    track.scrollTo({ left: target.offsetLeft, behavior: calm ? 'auto' : 'smooth' });
  }

  // Show a picture as the current one at once, before the row has scrolled to it
  function choose(index) {
    chosen = index;
    current = index;
    previous.hidden = index === 0;
    next.hidden = index === slides.length - 1;
    mark(index);
    count.textContent = sentence(index);
    go(index);
  }

  // The row has stopped, or the visitor moved it themselves: the dots follow the row again
  function settle() {
    chosen = null;
    update();
  }

  dots.forEach((dot, index) => dot.addEventListener('click', () => choose(index)));
  track.addEventListener('scrollend', settle);
  ['pointerdown', 'wheel', 'keydown'].forEach((type) => track.addEventListener(type, () => { chosen = null; }, { passive: true }));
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
  if (dotRow) {
    dotRow.hidden = false;
  }
  update();
}

// The carousels are on the page once it has loaded
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-carousel]').forEach(setUp);
});
