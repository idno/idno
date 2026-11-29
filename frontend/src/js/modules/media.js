/**
 * Media inputs — vanilla JS.
 *
 * Provides:
 *   - previewImage()  — client-side image preview before upload
 *   - initMediaInputs() — auto-wires file inputs with class .image-file-input
 */

/**
 * Preview an image file in the browser before uploading.
 *
 * @param {HTMLInputElement} input – The file input element.
 * @param {HTMLImageElement} previewImg – The <img> element to show the preview in.
 * @returns {Promise<string>} – Resolves with the data URL of the preview.
 */
export function previewImage(input, previewImg) {
    return new Promise((resolve, reject) => {
        if (!input.files || !input.files[0]) {
            reject(new Error('No file selected'));
            return;
        }

        const reader = new FileReader();
        reader.onload = (e) => {
            if (previewImg) {
                previewImg.src = e.target.result;
                previewImg.style.display = '';
            }
            resolve(e.target.result);
        };
        reader.onerror = () => reject(new Error('File read error'));
        reader.readAsDataURL(input.files[0]);
    });
}

/**
 * Wire up all .image-file-input containers on the page.
 * Each container is expected to have:
 *   - an <input type="file"> element
 *   - an <img class="preview"> element
 *   - a <span class="photo-filename"> element
 */
export function initMediaInputs() {
    document.querySelectorAll('.image-file-input input[type=file]').forEach((input) => {
        input.addEventListener('change', () => {
            const container = input.closest('.image-file-input');
            if (!container) return;

            const img = container.querySelector('.preview');
            const filenameSpan = container.querySelector('.photo-filename');

            if (input.files && input.files[0] && img) {
                previewImage(input, img);
                if (filenameSpan) {
                    const nextText = filenameSpan.getAttribute('data-nexttext');
                    if (nextText) filenameSpan.textContent = nextText;
                }
            }
        });
    });
}

// Auto-init on page load
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMediaInputs);
} else {
    initMediaInputs();
}
