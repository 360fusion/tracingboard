// Checks on a lodge's public website page in a browser (full run, section L): text contrast against WCAG AA, the phone
// menu by keyboard, and every link and button reachable with Tab. Each returns a list of problems (empty when it passes).

/**
 * Text whose colour is too close to the colour behind it: 4.5:1, or 3:1 for large text (24px, or 18.66px bold).
 * Text over a picture or gradient is skipped (its background cannot be read), as is hidden text.
 */
export const contrastProblems = (page) => page.evaluate(() => {
    const ctx = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
    // The browser turns any colour syntax (oklch, color-mix, var) into sRGB for us.
    const rgba = (css) => {
        ctx.clearRect(0, 0, 1, 1);
        ctx.fillStyle = '#000';
        ctx.fillStyle = css;
        ctx.fillRect(0, 0, 1, 1);
        const [r, g, b, a] = ctx.getImageData(0, 0, 1, 1).data;
        return [r, g, b, a / 255];
    };
    const over = ([r, g, b, a], [R, G, B]) => [r * a + R * (1 - a), g * a + G * (1 - a), b * a + B * (1 - a), 1];
    const lum = (c) => c.slice(0, 3).map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4))
        .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    const ratio = (a, b) => { const [hi, lo] = [lum(a), lum(b)].sort((x, y) => y - x); return (hi + 0.05) / (lo + 0.05); };

    // The background behind an element: its own and its ancestors' colours laid over white; null over a picture.
    const background = (el) => {
        const layers = [];
        for (let node = el; node; node = node.parentElement) {
            const style = getComputedStyle(node);
            if (style.backgroundImage !== 'none') return null;
            const colour = rgba(style.backgroundColor);
            if (colour[3] > 0) layers.push(colour);
            if (colour[3] === 1) break;
        }
        return layers.reverse().reduce((under, layer) => over(layer, under), [255, 255, 255, 1]);
    };

    const problems = [];
    for (const el of document.body.querySelectorAll('*')) {
        const ownText = [...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.textContent).join('').trim();
        if (!ownText || el.closest('[aria-hidden="true"], script, style, noscript, template')) continue;
        const style = getComputedStyle(el);
        const box = el.getBoundingClientRect();
        if (style.visibility !== 'visible' || box.width < 2 || box.height < 2 || Number(style.opacity) === 0) continue;
        const bg = background(el);
        if (!bg) continue;
        // A faded element or parent (opacity) fades its text into the background.
        let opacity = 1;
        for (let node = el; node; node = node.parentElement) opacity *= Number(getComputedStyle(node).opacity);
        const [r, g, b, a] = rgba(style.color);
        const fg = over([r, g, b, a * opacity], bg);
        const size = parseFloat(style.fontSize);
        const large = size >= 24 || (size >= 18.66 && Number(style.fontWeight) >= 700);
        const found = ratio(fg, bg);
        if (found < (large ? 3 : 4.5)) {
            problems.push(`"${ownText.slice(0, 40)}" ${found.toFixed(2)}:1 (${style.color} on rgb(${bg.slice(0, 3).map(Math.round).join(',')}))`);
        }
    }
    return problems;
});

const focused = (page) => page.evaluate(() => {
    const el = document.activeElement;
    return el && el !== document.body ? (el.id || el.getAttribute('href') || el.textContent.trim().slice(0, 30)) : null;
});

/**
 * On a phone-sized page: Tab reaches the Menu button, Enter opens the menu, Tab stays inside the menu (button and its
 * links), Escape closes it and leaves focus on the button.
 */
export async function menuKeyboardProblems(page) {
    const problems = [];
    const button = await page.$('button[aria-controls="site-menu"]');
    if (!button) return ['no Menu button on the page'];

    let reached = false;
    for (let i = 0; i < 30 && !reached; i++) {
        await page.keyboard.press('Tab');
        reached = await page.evaluate(() => document.activeElement?.getAttribute('aria-controls') === 'site-menu');
    }
    if (!reached) return ['Tab never reaches the Menu button'];

    await page.keyboard.press('Enter');
    if (await page.$eval('button[aria-controls="site-menu"]', (b) => b.getAttribute('aria-expanded')) !== 'true') problems.push('Enter does not open the menu');

    const inMenu = () => page.evaluate(() => !!document.activeElement?.closest('#site-menu') || document.activeElement?.getAttribute('aria-controls') === 'site-menu');
    const links = await page.$$eval('#site-menu a, #site-menu button', (els) => els.length);
    for (let i = 0; i < links + 2; i++) {
        await page.keyboard.press('Tab');
        if (!(await inMenu())) { problems.push(`Tab leaves the open menu (to ${await focused(page)})`); break; }
    }
    await page.keyboard.down('Shift');
    for (let i = 0; i < links + 2; i++) {
        await page.keyboard.press('Tab');
        if (!(await inMenu())) { problems.push(`Shift+Tab leaves the open menu (to ${await focused(page)})`); break; }
    }
    await page.keyboard.up('Shift');

    await page.keyboard.press('Escape');
    if (await page.$eval('button[aria-controls="site-menu"]', (b) => b.getAttribute('aria-expanded')) !== 'false') problems.push('Escape does not close the menu');
    if (!(await page.evaluate(() => document.activeElement?.getAttribute('aria-controls') === 'site-menu'))) problems.push(`focus is not back on the Menu button (on ${await focused(page)})`);
    return problems;
}

/** Visible links and buttons that Tab never reaches, going once round the whole page (the closed phone menu's links are
 * left to menuKeyboardProblems). */
export async function unreachableProblems(page) {
    await page.evaluate(() => {
        document.activeElement?.blur();
        window.__tabbed = new Set();
        document.addEventListener('focusin', (e) => window.__tabbed.add(e.target), true);
    });
    const total = await page.evaluate(() => document.querySelectorAll('a[href], button, input, select, textarea, [tabindex]').length);
    for (let i = 0; i < total + 5; i++) await page.keyboard.press('Tab');
    return page.evaluate(() => [...document.querySelectorAll('a[href], button:not([disabled]), input:not([type=hidden]):not([disabled]), select, textarea')]
        .filter((el) => el.getClientRects().length && getComputedStyle(el).visibility === 'visible' && !el.closest('[aria-hidden="true"], [inert]'))
        .filter((el) => !window.__tabbed.has(el))
        .map((el) => `${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent).trim().slice(0, 40)}"`));
}
