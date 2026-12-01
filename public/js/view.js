/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * Page with an embedded website (templates/view.html.twig): sizes the frame to the rest of the
 * window and removes the loading indicator when the website has loaded.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */
(function () {
    'use strict';

    const frame = document.getElementById('mm-view-frame');
    if (!frame) {
        return;
    }
    const iframe = frame.querySelector('iframe');
    const loading = frame.querySelector('.mm-view-loading');

    /**
     * Height from the top of the frame to the bottom of the window, less what comes below the frame
     * (e.g. the footer of the Menu Manager, also as the strip of a footer hiding at the edge), so
     * the page itself does not scroll (at least 300 px).
     */
    function resize() {
        const box = frame.getBoundingClientRect();
        const top = box.top + window.scrollY;
        // What follows the frame: the footer of the Menu Manager, with the room it takes in the page
        // (its height and margins; hiding at the edge, a negative margin leaves only its strip, and
        // the part moved out of the window with "transform" is cut off in view.css). Not measured
        // from the end of the page: GLPI's page is at least as high as the window, which would
        // count the frame itself.
        const footer = document.querySelector('.mm-footer');
        const style = footer ? window.getComputedStyle(footer) : null;
        const below = footer ? Math.max(0, footer.offsetHeight + parseFloat(style.marginTop) + parseFloat(style.marginBottom)) : 0;
        frame.style.height = Math.max(300, window.innerHeight - top - below) + 'px';
    }

    function hideLoading() {
        if (loading) {
            loading.remove();
        }
    }

    // A website that forbids embedding also fires "load" (with the browser's error page), so the
    // indicator always goes away; after 15 seconds at the latest for very slow websites.
    iframe.addEventListener('load', hideLoading);
    window.setTimeout(hideLoading, 15000);

    resize();
    window.addEventListener('resize', resize);
    // The header and menu of GLPI may still change their size after loading (fonts, images).
    window.addEventListener('load', resize);
    // The footer is built by menumanager.js (it may come after this script): measured again when
    // something below the frame changes its size
    if (window.ResizeObserver) {
        // (the result does not depend on the height of the frame, so resizing it settles at once)
        new ResizeObserver(resize).observe(document.body);
    }
})();
