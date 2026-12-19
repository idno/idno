/**
 * The address of the site's front page, which every request a script makes is built on.
 *
 * The page's shell prints it on the root element (`data-site-url`), so a site in a subdirectory works. A page
 * without it (a plugin's own shell) is taken to be at the root of its host.
 *
 * @returns {string} An absolute address that ends in a slash.
 */
export function siteUrl() {
    const printed = document.documentElement.dataset.siteUrl || '';
    try {
        const url = new URL(printed || '/', window.location.href).toString();
        return url.endsWith('/') ? url : url + '/';
    } catch (e) {
        return window.location.origin + '/';
    }
}
