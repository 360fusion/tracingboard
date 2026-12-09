<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { completeTitle } from '@/Support/pageTitle';
import { computed } from 'vue';
import BlockRenderer from '@/Components/Blocks/BlockRenderer.vue';
import PublicHeader from '@/Components/Site/PublicHeader.vue';
import PublicFooter from '@/Components/Site/PublicFooter.vue';
import AnnouncementBar from '@/Components/Site/AnnouncementBar.vue';
import CookieNotice from '@/Components/Site/CookieNotice.vue';
import LatestNewsSidebar from '@/Components/Site/LatestNewsSidebar.vue';
import UiIcon from '@/Components/Ui/UiIcon.vue';
import { themeClasses, withSiteStyle, DEFAULT_THEME_KEY } from '@/Support/siteThemes';
import { usePlatformLinkGuard } from '@/Composables/usePlatformCheck';

const props = defineProps({
    club: Object,
    page: Object,
    site: { type: Object, default: () => ({}) },
    navigation: Array,
    footerNavigation: { type: Array, default: () => [] },
    // Set when the page is opened through its private preview link (see PageAdminController::previewLink).
    preview: { type: Object, default: null },
    latestPosts: Array,
    upcomingEvents: Array,
    membershipPlans: Array,
    donations: Array,
    calendar: { type: Object, default: null },
    previewTheme: String,
    // Set for a news article: the latest other articles, shown in a column beside the article's own elements.
    articleSidebar: { type: Object, default: null },
    // A province group's home lists its sections; a section's chapters page lists its order's lodges or chapters.
    sections: { type: Array, default: null },
    chapters: { type: Array, default: null },
    // A section's provincial officers page.
    officers: { type: Array, default: null },
});

const currentThemeKey = computed(() => props.previewTheme || props.club?.website_theme || DEFAULT_THEME_KEY);
const theme = computed(() => withSiteStyle(themeClasses(currentThemeKey.value, props.site.custom_color_schemes), props.site));

// An article page keeps its heading across the full width and puts the rest in a column beside the sidebar. The column
// is not a full-bleed stripe, so its elements are drawn the way a boxed theme draws them.
const headerBlocks = computed(() => (props.page.blocks || []).filter((b) => b.type === 'post_header'));
const bodyBlocks = computed(() => (props.page.blocks || []).filter((b) => b.type !== 'post_header'));
// A page that opens with a titled hero, slideshow or article header shows that title as its main heading (h1); any
// other page gets a hidden one, so every page has exactly one.
const leadBlock = computed(() => {
    const first = (props.page.blocks || [])[0];
    const title = first && (['hero', 'post_header'].includes(first.type) ? first.title : first.type === 'slideshow' ? first.heading : null);
    return title ? first : null;
});
const columnTheme = computed(() => ({ ...theme.value, layout: 'boxed' }));

const pageTitle = computed(() => completeTitle(`${props.page.meta_title || props.page.title} ${props.site.title_suffix || '- ' + props.club.name}`));

const inertiaPage = usePage();

// On the static website, links to the platform check it answers first; if not, the visitor stays here and is told why.
const { notice: platformNotice } = usePlatformLinkGuard(inertiaPage.props.staticSite);

const getSiteUrl = (urlPath) => {
    if (!urlPath) return '';
    // On the lodge's own domain its pages live at the root, not under /site/{club}.
    const prefix = `/site/${props.club.slug}`;
    const staticSite = inertiaPage.props.staticSite;
    if (staticSite && (urlPath === prefix || urlPath.startsWith(`${prefix}/`))) {
        // On the static website: the site's own pages are files at the root; events, bookings, documents, forms
        // and members-only pages still need the server, so they go to the platform.
        const rest = urlPath.slice(prefix.length);
        const path = rest.replace(/^\//, '').split(/[?#]/)[0];
        const needsServer = (staticSite.server_paths || []).includes(path.split('/')[0]) || (staticSite.server_pages || []).includes(path);
        // `base` is only set when an admin previews a version under the Publish screen's address.
        return needsServer ? `${staticSite.platform}${urlPath}` : `${staticSite.base || ''}${rest || '/'}`;
    }
    if (inertiaPage.props.onClubDomain && (urlPath === prefix || urlPath.startsWith(`${prefix}/`))) return urlPath.slice(prefix.length) || '/';
    if (!props.previewTheme) return urlPath;
    if (urlPath.startsWith('/site/') || urlPath.includes('/site/')) {
        const separator = urlPath.includes('?') ? '&' : '?';
        return `${urlPath}${separator}preview_theme=${encodeURIComponent(props.previewTheme)}`;
    }
    return urlPath;
};
</script>

<template>
    <!-- The description, share image and the rest of the head are written by the server (app.blade.php). -->
    <Head :title="pageTitle" />

    <div :class="['min-h-dvh transition-colors duration-300', theme.wrapper]" :style="theme.cssVars">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-[200] focus:px-4 focus:py-2 focus:rounded-xl focus:bg-[var(--cm-accent-deep)] focus:text-white focus:font-bold focus:text-sm focus:shadow-lg">
            Skip to main content
        </a>

        <!-- Theme Preview Top Bar -->
        <div v-if="previewTheme" class="bg-amber-400 text-amber-950 px-4 py-2.5 text-center text-xs font-bold sticky top-0 z-[100] flex items-center justify-center gap-3 shadow-md border-b border-amber-500/30">
            <span class="inline-flex items-center gap-1.5"><UiIcon name="eye" />Theme preview mode: <strong>{{ currentThemeKey }}</strong></span>
            <span class="text-[11px] opacity-80">(This theme is currently being previewed and is not applied live to visitors.)</span>
            <Link :href="`/${club.slug}/admin/pages`" class="ml-2 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl bg-amber-950 text-white font-medium hover:bg-amber-900 transition-colors text-[11px]">
                <UiIcon name="arrow-left" />Back to website builder
            </Link>
        </div>

        <AnnouncementBar :announcement="site.announcement" :club-slug="club.slug" />

        <!-- Draft preview of a page that may not be live yet -->
        <div v-if="preview" class="bg-[var(--cm-accent-deep)] text-white px-4 py-2.5 text-center text-xs font-bold sticky top-0 z-[100] shadow-md">
            <UiIcon name="lock" class="inline-block align-[-3px] mr-1" />Draft preview<span v-if="preview.has_draft"> of the unpublished draft</span>. <span v-if="!preview.is_live" class="opacity-90">This page is not live, so only people with this link can see it.</span><span v-else class="opacity-90">Visitors see the live page.</span>
        </div>

        <!-- Public Website Header / Nav (a page can show only the logo, or no header at all) -->
        <PublicHeader
            v-if="page.header_style !== 'hidden'"
            :mode="page.header_style"
            :club="club"
            :theme="theme"
            :navigation="navigation"
            :current-page="page"
            :settings="site"
            :resolve-url="getSiteUrl"
            :interactive="true"
        />

        <!-- Page blocks -->
        <main id="main-content">
            <h1 v-if="!leadBlock" class="sr-only">{{ page.meta_title || page.title }}</h1>
            <template v-if="articleSidebar">
                <BlockRenderer
                :lead-block-id="leadBlock?.id ?? null"
                    :blocks="headerBlocks"
                    :theme="theme"
                    :club="club"
                    :latest-posts="latestPosts"
                    :upcoming-events="upcomingEvents"
                    :membership-plans="membershipPlans"
                    :donations="donations"
                    :calendar="calendar"
                    :interactive="true"
                    :resolve-url="getSiteUrl"
                />
                <div class="mx-auto grid max-w-7xl gap-12 px-4 sm:px-6 pb-12 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div class="-mx-6 min-w-0">
                        <BlockRenderer
                :lead-block-id="leadBlock?.id ?? null"
                            :blocks="bodyBlocks"
                            :theme="columnTheme"
                            :club="club"
                            :latest-posts="latestPosts"
                            :upcoming-events="upcomingEvents"
                            :membership-plans="membershipPlans"
                            :donations="donations"
                            :calendar="calendar"
                            :interactive="true"
                            :resolve-url="getSiteUrl"
                        />
                    </div>
                    <div class="lg:sticky lg:top-24 lg:self-start">
                        <LatestNewsSidebar :sidebar="articleSidebar" :theme="theme" :resolve-url="getSiteUrl" />
                    </div>
                </div>
            </template>
            <BlockRenderer
                :lead-block-id="leadBlock?.id ?? null" v-else-if="!chapters && !officers"
                :blocks="page.blocks"
                :theme="theme"
                :club="club"
                :latest-posts="latestPosts"
                :upcoming-events="upcomingEvents"
                :membership-plans="membershipPlans"
                :donations="donations"
                :calendar="calendar"
                :interactive="true"
                :resolve-url="getSiteUrl"
            />
            <ul v-if="sections?.length" class="mx-auto max-w-3xl px-4 sm:px-6 py-10 space-y-3">
                <li v-for="section in sections" :key="section.url">
                    <a :href="getSiteUrl(section.url)" class="block rounded-xl border border-current/20 p-4 font-semibold hover:bg-current/5">
                        {{ section.name }}<span v-if="section.order" class="block text-sm font-normal opacity-70">{{ section.order }}</span>
                    </a>
                </li>
            </ul>
            <div v-if="officers" class="mx-auto max-w-3xl px-4 sm:px-6 py-10 space-y-3">
                <h2 class="text-2xl font-bold">{{ page.title }}</h2>
                <div v-for="(officer, i) in officers" :key="i" class="rounded-xl border border-current/20 p-4">
                    <div class="text-sm opacity-70">{{ officer.office }}</div>
                    <div class="font-semibold">{{ [officer.rank, officer.name].filter(Boolean).join(' ') }}</div>
                </div>
            </div>
            <div v-if="chapters" class="mx-auto max-w-3xl px-4 sm:px-6 py-10 space-y-3">
                <h2 class="text-2xl font-bold">{{ page.title }}</h2>
                <p v-if="!chapters.length" class="opacity-70">No chapters are listed yet.</p>
                <div v-for="chapter in chapters" :key="chapter.name + chapter.number" class="rounded-xl border border-current/20 p-4">
                    <div class="font-semibold">
                        <a v-if="chapter.site_url" :href="chapter.site_url" class="underline">{{ chapter.name }}</a>
                        <template v-else>{{ chapter.name }}</template>
                        <span v-if="chapter.number"> No. {{ chapter.number }}</span>
                    </div>
                    <div v-if="chapter.hall || chapter.town" class="text-sm opacity-70">{{ [chapter.hall, chapter.town].filter(Boolean).join(', ') }}</div>
                    <div v-if="chapter.meets" class="text-sm opacity-70">{{ chapter.meets }}</div>
                </div>
            </div>
        </main>

        <!-- Public Footer -->
        <PublicFooter
            :club="club"
            :theme="theme"
            :navigation="navigation"
            :footer-links="footerNavigation"
            :settings="site"
            :resolve-url="getSiteUrl"
            :interactive="true"
        />

        <div v-if="platformNotice" role="alert" class="fixed inset-x-4 bottom-4 z-[150] mx-auto flex max-w-lg items-start gap-3 rounded-xl border border-white/20 bg-[var(--cm-night)] px-4 py-3 text-sm text-white shadow-lg">
            <UiIcon name="warning" class="mt-0.5" />
            <p class="flex-1">{{ platformNotice }}</p>
            <button type="button" class="shrink-0 font-bold hover:underline" @click="platformNotice = ''">Close</button>
        </div>

        <CookieNotice v-if="site.tracking && !previewTheme && !preview" :tracking="site.tracking" :club-slug="club.slug" />
    </div>
</template>
