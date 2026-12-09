<script setup>
// Renders a club's public-site header. Used by both the website builder's live preview (Admin/PageList.vue,
// interactive: false) and the real public page (Public/Site.vue, interactive: true), so what an admin
// configures is exactly what a visitor sees.
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import SiteAccountMenu from '@/Components/Site/SiteAccountMenu.vue';
import UiIcon from '@/Components/Ui/UiIcon.vue';

const props = defineProps({
    club: { type: Object, required: true },
    theme: { type: Object, required: true },
    navigation: { type: Array, default: () => [] },
    currentPage: { type: Object, default: () => ({}) },
    settings: { type: Object, default: () => ({}) },
    resolveUrl: { type: Function, default: (url) => url },
    // 'logo_only' drops the menu and buttons (a landing page); the page can also hide the whole header, which
    // the page itself does by not rendering this component.
    mode: { type: String, default: 'full' },
    // false in the website builder's own preview, so clicking around a mockup header can never navigate you
    // away from the builder.
    interactive: { type: Boolean, default: true },
});

// A non-interactive preview renders plain <span>s instead of <Link>s so nothing is clickable.
const Tag = computed(() => (props.interactive ? Link : 'span'));

const isCentered = computed(() => props.settings.header_layout === 'logo_center');
const showLogo = computed(() => props.settings.header_show_logo ?? true);
const showTagline = computed(() => props.settings.header_show_tagline ?? true);
const showAccountLinks = computed(() => props.settings.header_show_account_links ?? true);
const ctaEnabled = computed(() => !!props.settings.header_cta_enabled && !!props.settings.header_cta_text && !!props.settings.header_cta_link);

const homeHref = computed(() => props.resolveUrl(`/site/${props.club.slug}`));

const navHref = (item) => props.resolveUrl(item.is_homepage ? `/site/${props.club.slug}` : `/site/${props.club.slug}/${item.slug}`);

// Below md the menu folds behind a button, so a site with many pages does not fill a phone's first screen with links.
const menuOpen = ref(false);
const menuButton = ref(null);
const menu = ref(null);

// While the phone menu is open, Tab cycles between the Menu button and the menu's links, and Escape closes it back
// onto the button.
const onMenuKeydown = (event) => {
    if (!menuOpen.value) return;
    if (event.key === 'Escape') {
        menuOpen.value = false;
        menuButton.value?.focus();
        return;
    }
    if (event.key !== 'Tab') return;
    const items = [menuButton.value, ...menu.value.querySelectorAll('a[href], button')];
    const at = items.indexOf(document.activeElement);
    if (at === -1) return;
    event.preventDefault();
    items[(at + (event.shiftKey ? -1 : 1) + items.length) % items.length].focus();
};
const hasMenu = computed(() => props.mode !== 'logo_only' && (props.navigation.length > 0 || ctaEnabled.value));

const isActiveNavItem = (item) => props.currentPage?.slug === item.slug || (props.currentPage?.is_homepage && item.is_homepage);
</script>

<template>
    <header :class="theme.header">
        <!-- Login / Member Area: always the top right corner, whether the logo is on the left or centred -->
        <div v-if="showAccountLinks && mode !== 'logo_only'" class="max-w-7xl mx-auto px-4 sm:px-6 pt-2 flex justify-end">
            <!-- A static copy of the site has no sign-in of its own. -->
            <SiteAccountMenu v-if="!$page.props.staticSite" :club="club" :theme="theme" :interactive="interactive" />
        </div>

        <div :class="['max-w-7xl mx-auto px-4 sm:px-6 flex', isCentered ? 'flex-col items-center py-5 gap-4' : 'min-h-20 py-3 items-center justify-between flex-wrap gap-y-2']" @keydown="onMenuKeydown">
            <component :is="Tag" :href="interactive ? homeHref : undefined" class="flex min-w-0 items-center gap-3 group">
                <template v-if="showLogo">
                    <img
                        v-if="club.logo_url"
                        :src="club.logo_url"
                        :alt="club.name"
                        class="w-10 h-10 rounded-xl object-cover shadow-lg group-hover:scale-105 transition-transform"
                    />
                    <div v-else class="w-10 h-10 rounded-xl bg-gradient-to-tr from-[var(--cm-accent)] to-[var(--cm-accent-deep)] flex items-center justify-center font-bold text-white shadow-lg shadow-[var(--cm-accent)]/20 group-hover:scale-105 transition-transform">
                        <UiIcon name="award" :size="20" />
                    </div>
                </template>
                <div class="min-w-0">
                    <div :class="['break-words font-extrabold text-lg transition-colors', theme.headerHeading || theme.headingText]">{{ club.name }}</div>
                    <div v-if="showTagline && club.tagline" :class="['text-xs', theme.headerBody || theme.bodyText]">{{ club.tagline }}</div>
                </div>
            </component>

            <button
                v-if="hasMenu"
                ref="menuButton"
                type="button"
                :class="['md:hidden inline-flex min-h-11 items-center gap-2 rounded-xl border px-4 text-sm font-semibold', theme.navInactive]"
                :aria-expanded="menuOpen ? 'true' : 'false'"
                aria-controls="site-menu"
                @click="menuOpen = !menuOpen"
            >
                <UiIcon :name="menuOpen ? 'x' : 'dots'" />
                Menu
            </button>

            <nav
                v-if="mode !== 'logo_only'"
                id="site-menu"
                ref="menu"
                aria-label="Site"
                :class="[menuOpen ? 'flex' : 'hidden', 'md:flex w-full md:w-auto flex-col md:flex-row items-stretch md:items-center gap-1 sm:gap-2 md:flex-wrap', isCentered ? 'md:justify-center' : '']"
            >
                <component
                    :is="Tag"
                    v-for="item in navigation"
                    :key="item.id"
                    :href="interactive ? navHref(item) : undefined"
                    :class="isActiveNavItem(item) ? theme.navActive : theme.navInactive"
                    :aria-current="isActiveNavItem(item) ? 'page' : undefined"
                    class="min-w-0 truncate md:max-w-[14rem] px-3 py-2.5 md:py-1.5 rounded-xl text-sm font-semibold border transition-all"
                    @click="menuOpen = false"
                >
                    {{ item.title }}
                </component>

                <component
                    :is="Tag"
                    v-if="ctaEnabled"
                    :href="interactive ? resolveUrl(settings.header_cta_link) : undefined"
                    :class="theme.headerCta || theme.heroCta"
                    class="md:ml-1 px-3.5 py-2.5 md:py-1.5 rounded-xl text-xs font-bold text-center shadow transition-all"
                    @click="menuOpen = false"
                >
                    {{ settings.header_cta_text }}
                </component>

            </nav>
        </div>
    </header>
</template>
