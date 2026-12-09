import { onBeforeUnmount, onMounted, ref } from 'vue';

const UP_KEY = 'cm-platform-up';

const knownUp = (platform) => {
    try {
        return sessionStorage.getItem(UP_KEY) === platform;
    } catch {
        return false;
    }
};

/**
 * Whether the platform answers (`/api/v1/ping`, CORS-open). A yes is remembered for the visit; a no is asked again on
 * the next click, so the site recovers as soon as the platform is back.
 */
export async function platformReachable(platform) {
    if (knownUp(platform)) return true;
    try {
        const response = await fetch(`${platform}/api/v1/ping`, { cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout(3000) });
        if (!response.ok) return false;
        try { sessionStorage.setItem(UP_KEY, platform); } catch { /* storage blocked: ask again next time */ }
        return true;
    } catch {
        return false;
    }
}

const noticeFor = (path, staticSite) => {
    if (/\/files\//.test(path)) return 'Documents are unavailable just now. Please try again later.';
    const page = path.split('/').filter(Boolean).pop() || '';
    if (path === '/login' || path.startsWith('/members') || (staticSite.server_pages || []).includes(page)) {
        return 'Signing in is unavailable just now. Please try again later.';
    }
    if (/\/(events|booking)(\/|$)/.test(path)) return 'Online booking is unavailable just now. Please try again later.';
    return 'This page is unavailable just now. Please try again later.';
};

/**
 * On a club's static website: every link to the platform (booking, documents, members-only pages, signing in) first
 * checks the platform answers. If it does not, the visitor stays on the page and `notice` says why.
 */
export function usePlatformLinkGuard(staticSite) {
    const notice = ref('');
    const platform = staticSite?.platform;

    const onClick = async (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('a[href]');
        if (!link) return;
        const url = new URL(link.href, window.location.href);
        if (url.origin !== new URL(platform).origin || knownUp(platform)) return;

        // Capture phase, so this runs before Inertia's <Link> handler (which would otherwise load the page itself).
        event.preventDefault();
        event.stopImmediatePropagation();
        notice.value = '';
        if (!(await platformReachable(platform))) {
            notice.value = noticeFor(url.pathname, staticSite);
        } else if (link.target === '_blank') {
            // A browser may block a new tab opened after the check: then open it here.
            const opened = window.open(url.href, '_blank');
            if (opened) opened.opener = null;
            else window.location.href = url.href;
        } else {
            window.location.href = url.href;
        }
    };

    onMounted(() => platform && document.addEventListener('click', onClick, true));
    onBeforeUnmount(() => document.removeEventListener('click', onClick, true));

    return { notice };
}
