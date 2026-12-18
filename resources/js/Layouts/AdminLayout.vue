<script setup>
import { ref, computed, markRaw, nextTick, onMounted, onBeforeUnmount, watch } from "vue";
import { Head, usePage, router } from "@inertiajs/vue3";
import { XMarkIcon } from "@heroicons/vue/24/outline";
import { sessionExpired } from "@/Composables/useSession.js";
import { isPageChange } from "@/Composables/pageSkeleton.js";
import { useSidebarState } from "@/Composables/useSidebarState.js";
import { useLayoutRealtime } from "@/Composables/useLayoutRealtime.js";
import { useNavBadges } from "@/Composables/useNavBadges.js";
import { useReportModals } from "@/Composables/useReportModals.js";
import SidebarNav from '@/Components/Layout/SidebarNav.vue';
import SidebarSearch from '@/Components/Layout/SidebarSearch.vue';
import ProfileEditModal from '@/Components/ProfileEditModal.vue';
import AdminTopbar from '@/Components/Layout/AdminTopbar.vue';
import ActingAsBanner from '@/Components/Layout/ActingAsBanner.vue';
import ImpersonationBanner from '@/Components/Impersonation/ImpersonationBanner.vue';
import SystemBanner from '@/Components/SystemBanner.vue';
import EnforcementBanner from '@/Components/Mfa/EnforcementBanner.vue';
import StepUpModal from '@/Components/Mfa/StepUpModal.vue';
import ReportDateRangeModal from '@/Components/Layout/ReportDateRangeModal.vue';
import SessionExpiredOverlay from '@/Components/Layout/SessionExpiredOverlay.vue';
import VersionHistoryModal from '@/Components/Layout/VersionHistoryModal.vue';
import WhatsNewModal from '@/Components/Layout/WhatsNewModal.vue';
import { runPendingSpotlight } from '@/Composables/useWhatsNewSpotlight';
import ApprovalReminderModal from '@/Components/Layout/ApprovalReminderModal.vue';
import InstallAppCard from '@/Components/Layout/InstallAppCard.vue';
import InstallAppHelp from '@/Components/Layout/InstallAppHelp.vue';
import SignatureSetupModal from '@/Components/Layout/SignatureSetupModal.vue';
import EmployeeIdSetupModal from '@/Components/Layout/EmployeeIdSetupModal.vue';
import EssentialInfoSetupModal from '@/Components/Layout/EssentialInfoSetupModal.vue';
import { openReport } from '@/Composables/useReportDrawer'
import AppLoadingOverlay from '@/Components/AppLoadingOverlay.vue'
import SosFloatingButton from '@/Components/Sos/SosFloatingButton.vue'
import MeetingRecorderWidget from '@/Components/Meetings/MeetingRecorderWidget.vue'
import PageSkeleton from '@/Components/PageSkeleton.vue';
import NoticeQueueModal from '@/Components/Notices/NoticeQueueModal.vue'
import EmergencyBorderOverlay from '@/Components/Sos/EmergencyBorderOverlay.vue'
import SosResponderAlertModal from '@/Components/Sos/SosResponderAlertModal.vue'
import SosMyStatusModal from '@/Components/Sos/SosMyStatusModal.vue'
import { menuItems } from './navigation.js';

const props = defineProps({ title: { type: String, default: '' } });

// --- Page + Auth ---
const page = usePage();
const appVersion = computed(() => page.props.appVersion ?? { current: '1.0.0', history: [] });
const user = computed(() => page.props.auth?.user || { role: { name: "Guest" }, name: "Guest" });
const roleName = computed(() => user.value.role?.name || "Guest");
const roleNames = computed(() => {
  const base = user.value.roleNames?.length ? user.value.roleNames : (roleName.value !== "Guest" ? [roleName.value] : []);
  return [
    ...base,
    // Synthetic roles: committee head / SA coordinator, AUH, advisory-schedule scope.
    ...(page.props.isPMRater ? ['PMRater'] : []),
    ...(page.props.isHazardMember ? ['HazardMember'] : []),
    ...(page.props.hasHazardStatement ? ['HazardStatement'] : []),
    ...(page.props.isFunctionHead ? ['FunctionHead'] : []),
    ...(page.props.isAUH ? ['AUH'] : []),
    ...(page.props.isClassRecordApprover ? ['ClassRecordApprover'] : []),
    ...(page.props.hasAdvisoryScheduleScope ? ['ScheduleAdvisory'] : []),
    ...(page.props.isAdmissionSlipSigner ? ['SlipSigner'] : []),
    ...(page.props.isLeapAdviser ? ['LeapAdviser'] : []),
    ...(page.props.isScmTeacherSigner ? ['ScmTeacherSigner'] : []),
  ];
});

// Permission set — populated by HandleInertiaRequests via shared Inertia props.
const userPermissions = computed(() => new Set(user.value.permissions ?? []));
const hasPerm = (...perms) => perms.some(p => userPermissions.value.has(p));
const isAdmin = computed(() => hasPerm('roles.assign'));

// --- Sidebar + realtime state (module-level, survives per-visit remounts) ---
const { collapsed, railCollapsed, isDesktop, mobileOpen } = useSidebarState();
const realtime = useLayoutRealtime();
const { chatUnreadCount, hasActiveEmergency, hasActiveSosAlert } = realtime;
const { getBadge, getGroupBadge } = useNavBadges(chatUnreadCount);
const reportModal = useReportModals();

const noticeQueueModal = ref(null);
const sosResponderModal = ref(null);
const myStatusModal = ref(null);
const sidebarSearch = ref(null);
const sidebarSearchQuery = ref('');
const asideEl = ref(null);
const closeDrawerButton = ref(null);
const mainEl = ref(null);

const showVersionModal = ref(false);
const showProfileModal = ref(false);
const showSignatureSetupModal = ref(false);
const whatsNewDismissed = ref(false); // the release-notes modal closed itself (its prop stays set until the next load)
const showEmployeeIdSetupModal = ref(false);
const showEssentialInfoSetupModal = ref(false);

function onSosTriggered(alertId) {
  localStorage.setItem('sos_my_active_alert_id', String(alertId));
  myStatusModal.value?.open(alertId);
}

// Reset the chat badge when landing on Chat.
watch(() => page.url, () => {
  if (route().current('chat.index')) chatUnreadCount.value = 0;
}, { immediate: true });

// --- Sidebar toggle (one control: rail on desktop, drawer on mobile) ---
const sidebarOpen = computed(() => (isDesktop.value ? !collapsed.value : mobileOpen.value));
let drawerReturnFocus = null;

const toggleSidebar = () => {
  if (isDesktop.value) {
    collapsed.value = !collapsed.value;
  } else {
    openDrawer(!mobileOpen.value);
  }
};

const openDrawer = (open) => {
  if (open) drawerReturnFocus = document.activeElement;
  mobileOpen.value = open;
};

// Off-canvas drawer must not be reachable by keyboard or screen reader.
const asideInert = computed(() => !isDesktop.value && !mobileOpen.value);
const drawerActive = computed(() => !isDesktop.value && mobileOpen.value);

watch(drawerActive, async (active) => {
  document.body.style.overflow = active ? 'hidden' : '';
  if (active) {
    await nextTick();
    closeDrawerButton.value?.focus();
  } else if (drawerReturnFocus?.isConnected) {
    drawerReturnFocus.focus();
    drawerReturnFocus = null;
  }
});

watch(isDesktop, (desktop) => { if (desktop) mobileOpen.value = false; });

const trapDrawerFocus = (event) => {
  if (event.key !== 'Tab' || !drawerActive.value || !asideEl.value) return;
  const focusable = [...asideEl.value.querySelectorAll('a[href], button:not([disabled]), input:not([disabled])')]
    .filter((el) => !el.closest('[inert]') && el.offsetParent !== null);
  if (!focusable.length) return;

  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
};

const handleKeydown = (event) => {
  if (event.key === 'Escape' && drawerActive.value && !event.defaultPrevented) {
    mobileOpen.value = false;
    return;
  }
  if ((event.ctrlKey || event.metaKey) && event.key.toLocaleLowerCase() === 'k') {
    event.preventDefault();
    if (!isDesktop.value) openDrawer(true);
    sidebarSearch.value?.focus();
  }
};

// Shadow under the topbar once content scrolls beneath it.
const scrolled = ref(false);
const handleScroll = () => { scrolled.value = window.scrollY > 4; };

const focusMain = () => mainEl.value?.focus();

// --- Skeleton loading ---
const isNavigating = ref(false);
let navTimer = null;
let removeStartListener;
let removeFinishListener;
let removeNavListener;

// Mandatory employee ID setup — server tells us via `needsEmployeeIdSetup`
// (always-present, not one-shot) whether employee_idno_new is still unset.
// Re-checked on every mount/navigation so it cannot be bypassed. The second
// mandatory prompt (DOB/address/emergency contact) only shows once this one
// is resolved — never simultaneously.
function checkEmployeeIdSetup() {
  if (page.props.needsEmployeeIdSetup) {
    showEmployeeIdSetupModal.value = true;
    showEssentialInfoSetupModal.value = false;
  } else {
    showEmployeeIdSetupModal.value = false;
    showEssentialInfoSetupModal.value = !!page.props.needsEssentialInfoSetup;
  }
}

onMounted(() => {
  runPendingSpotlight(); // "Show me" from a What's New slide (no-op without ?tour=)
  // Skeleton for page changes only: not saves, and not background reloads such as a timed refresh
  removeStartListener = router.on('start', (event) => {
    if (isPageChange(event.detail.visit)) {
      navTimer = setTimeout(() => { isNavigating.value = true; }, 150);
    }
  });

  // 'finish' fires for every request (success, error, cancel). A background one must not end a page change.
  removeFinishListener = router.on('finish', (event) => {
    if (event.detail.visit.async) return;
    clearTimeout(navTimer);
    isNavigating.value = false;
  });

  removeNavListener = router.on('navigate', () => {
    mobileOpen.value = false;
    sidebarSearchQuery.value = '';
    // Mandatory setup prompts cannot be dismissed or bypassed by clicking away.
    checkEmployeeIdSetup();
  });

  window.addEventListener('keydown', handleKeydown);
  window.addEventListener('scroll', handleScroll, { passive: true });
  handleScroll();

  realtime.bind({
    onEmergencyAlert: (payload) => noticeQueueModal.value?.receiveEmergencyAlert(payload),
    onSosAlert: (payload) => sosResponderModal.value?.receiveNewAlert(payload),
  });
  if (user.value.id) {
    realtime.start({ userId: user.value.id, canRespond: hasPerm('sos.respond'), canChat: hasPerm('chat.access') });
  }

  const savedAlertId = localStorage.getItem('sos_my_active_alert_id');
  if (savedAlertId) {
    myStatusModal.value?.open(Number(savedAlertId));
  }

  // Digital signature setup prompt — one-shot flag set at login (consumed
  // server-side), shown only while signature image or PIN is still missing.
  const u = page.props.auth?.user;
  if (
    page.props.promptSignatureSetup &&
    u && (!u.electronic_signature || !u.has_signature_pin) &&
    !route().current('profile.signature')
  ) {
    showSignatureSetupModal.value = true;
  }

  // Mandatory hire year/month prompt — not dismissable, forced until answered.
  checkEmployeeIdSetup();
});

onBeforeUnmount(() => {
  removeStartListener?.();
  removeFinishListener?.();
  removeNavListener?.();
  window.removeEventListener('keydown', handleKeydown);
  window.removeEventListener('scroll', handleScroll);
  clearTimeout(navTimer);
  realtime.unbind();
  document.body.style.overflow = '';
});

// --- Menu (permission/role filtered) ---
// `name` may be one route pattern or several joined by "|" (e.g. a child that owns a few related pages).
const isActive = (name) => name && name.split('|').some((pattern) => route().current(pattern));

// Children render alphabetically, with explicitly pinned self-service entries
// first, followed by dashboard entries (any label containing "Dashboard",
// e.g. "MIS Dashboard"). Items within the same tier sort alphabetically.
// Applies only to children — the TOP-LEVEL array keeps its curated order
// (section headers interleave it; sorting would destroy the grouping).
const childSortTier = (item) => {
  if (item.pinToTop) return 0;
  if (item.label.includes("Dashboard")) return 1;
  return 2;
};

const sortChildren = (items) =>
  items.sort((a, b) =>
    childSortTier(a) - childSortTier(b)
    || a.label.localeCompare(b.label)
  );

const filterMenuByRole = (items, userRoleNames) =>
  items
    .filter((item) => {
      // Hide when the user holds any excluded permission (e.g. show "My
      // Schedule" only to users who DON'T have the manage-level "Schedules").
      if (item.excludePermissions?.length && hasPerm(...item.excludePermissions)) {
        return false;
      }
      // Opt-in role override: show even without the item's permissions when
      // the user holds any of these roles (e.g. AUH sees "Schedules" without
      // faculty_loading.manage — the page itself scopes them to their unit).
      if (item.orRoles?.some((r) => userRoleNames.includes(r))) {
        return true;
      }
      if (item.permissions?.length) {
        return hasPerm(...item.permissions);
      }
      return item.roles?.some((r) => userRoleNames.includes(r)) ?? true;
    })
    .map((item) =>
      item.children
        ? { ...item, icon: item.icon ? markRaw(item.icon) : item.icon, children: sortChildren(filterMenuByRole(item.children, userRoleNames)) }
        : item
    );

const filteredMenu = computed(() => filterMenuByRole(menuItems, roleNames.value));

// Sidebar group that holds the current page — shown as context in the topbar.
const activeGroupLabel = computed(() => {
  void page.url; // route().current() is not reactive; re-evaluate on navigation
  return filteredMenu.value.find((item) => item.children?.some((c) => isActive(c.routeName)))?.label ?? '';
});

// --- Sidebar search ---
const normalizeSidebarSearch = (value) =>
  String(value ?? '')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLocaleLowerCase()
    .replace(/\s+/g, ' ')
    .trim();

const normalizedSidebarSearch = computed(() => normalizeSidebarSearch(sidebarSearchQuery.value));
const isSidebarSearching = computed(() => normalizedSidebarSearch.value.length > 0);

const sidebarItemMatches = (item, query, context = []) => {
  const keywords = Array.isArray(item.keywords) ? item.keywords : [item.keywords];
  const searchableText = [item.label, ...keywords, ...context]
    .filter(Boolean)
    .map(normalizeSidebarSearch)
    .join(' ');

  return query.split(' ').every((term) => searchableText.includes(term));
};

// Search only the already-authorized menu. This preserves the existing
// permission boundary and prevents hidden module labels from being exposed.
const searchedMenu = computed(() => {
  const query = normalizedSidebarSearch.value;
  if (!query) return filteredMenu.value;

  return filteredMenu.value.flatMap((item) => {
    // Section dividers add noise to a compact result list.
    if (item.type === 'section') return [];

    if (!item.children) {
      return sidebarItemMatches(item, query) ? [item] : [];
    }

    const children = sidebarItemMatches(item, query)
      ? item.children
      : item.children.filter((child) => sidebarItemMatches(child, query, [item.label]));

    return children.length ? [{ ...item, children }] : [];
  });
});

const sidebarSearchResultCount = computed(() =>
  searchedMenu.value.reduce(
    (total, item) => total + (item.children?.length ?? (item.type === 'section' ? 0 : 1)),
    0,
  )
);
</script>

<template>
  <Head :title="props.title" />

  <a
    href="#main-content"
    class="sr-only rounded-lg bg-white px-4 py-2 text-sm font-medium text-indigo-700 shadow-lg ring-2 ring-indigo-500 focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[60]"
    @click.prevent="focusMain"
  >
    Skip to main content
  </a>

  <div class="flex min-h-screen flex-col bg-canvas">
    <ImpersonationBanner />
    <ActingAsBanner />
    <SystemBanner v-if="page.props.systemBanner" :text="page.props.systemBanner.text" :level="page.props.systemBanner.level" />
    <div class="flex min-h-screen flex-1">
      <!-- Mobile backdrop -->
      <Transition
        enter-active-class="transition-opacity duration-200"
        leave-active-class="transition-opacity duration-150"
        enter-from-class="opacity-0"
        leave-to-class="opacity-0"
      >
        <div
          v-if="mobileOpen"
          class="fixed inset-0 z-30 bg-slate-900/40 backdrop-blur-sm md:hidden"
          aria-hidden="true"
          @click="mobileOpen = false"
        />
      </Transition>

      <!-- Sidebar -->
      <aside
        id="app-sidebar"
        ref="asideEl"
        :inert="asideInert ? '' : null"
        :role="drawerActive ? 'dialog' : null"
        :aria-modal="drawerActive ? 'true' : null"
        :aria-label="drawerActive ? 'Navigation menu' : null"
        :class="[
          'z-40 flex flex-shrink-0 flex-col bg-white transition-[width,transform] duration-300 motion-reduce:transition-none',
          'shadow-xl ring-1 ring-slate-200/70 md:border-r md:border-slate-200 md:shadow-none md:ring-0',
          'fixed bottom-0 left-0 top-[var(--imp-banner-h,0px)] md:sticky md:bottom-auto md:left-auto md:top-[var(--imp-banner-h,0px)] md:h-[calc(100vh-var(--imp-banner-h,0px))]',
          mobileOpen ? 'translate-x-0' : '-translate-x-full md:translate-x-0',
          railCollapsed ? 'w-72 md:w-[68px]' : 'w-72 md:w-60',
        ]"
        @keydown="trapDrawerFocus"
      >
        <!-- Logo -->
        <div
          class="flex h-14 shrink-0 items-center gap-3 border-b border-slate-200/70 px-4"
          title="Atlas — Centralized Management Information System"
        >
          <template v-if="railCollapsed">
            <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="mx-auto h-8 w-8 shrink-0 object-contain night:hidden" />
            <img src="/images/atlas-mark-white.png?v=2" alt="Atlas" class="mx-auto hidden h-8 w-8 shrink-0 object-contain night:block" />
          </template>
          <template v-else>
            <img src="/images/atlas-logo-compact.png?v=2" alt="Atlas" class="mx-auto h-8 w-auto min-w-0 object-contain night:hidden" />
            <img src="/images/atlas-logo-white.png?v=2" alt="Atlas" class="mx-auto hidden h-8 w-auto min-w-0 object-contain night:block" />
          </template>
          <!-- Close button (mobile only) -->
          <button
            ref="closeDrawerButton"
            type="button"
            class="ml-auto inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 md:hidden"
            aria-label="Close navigation menu"
            @click="mobileOpen = false"
          >
            <XMarkIcon class="h-5 w-5" />
          </button>
        </div>

        <SidebarSearch
          ref="sidebarSearch"
          v-model="sidebarSearchQuery"
          :collapsed="railCollapsed"
          :searching="isSidebarSearching"
          :result-count="sidebarSearchResultCount"
          @expand="collapsed = false"
        />

        <SidebarNav
          :menu="searchedMenu"
          :collapsed="railCollapsed"
          :searching="isSidebarSearching"
          :result-count="sidebarSearchResultCount"
          :is-active="isActive"
          :get-badge="getBadge"
          :get-group-badge="getGroupBadge"
          @open-report="reportModal.open"
          @clear-search="sidebarSearchQuery = ''"
        />

        <!-- Version footer -->
        <div class="shrink-0 border-t border-slate-200/70 px-3 py-3">
          <button
            type="button"
            class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-xs text-slate-500 transition-colors hover:bg-slate-50 hover:text-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="railCollapsed ? 'justify-center' : 'justify-between'"
            :title="railCollapsed ? 'View changelog' : null"
            @click="showVersionModal = true"
          >
            <span class="font-mono" :class="railCollapsed ? 'text-[9px] font-bold' : ''">v{{ appVersion.current }}</span>
            <span v-if="!railCollapsed" class="text-slate-400">What's new</span>
            <span v-else class="sr-only">View changelog</span>
          </button>
        </div>
      </aside>

      <VersionHistoryModal
        :show="showVersionModal"
        :app-version="appVersion"
        :is-admin="isAdmin"
        @close="showVersionModal = false"
      />

      <WhatsNewModal @dismissed="whatsNewDismissed = true" />
      <ApprovalReminderModal :blocked="showEmployeeIdSetupModal || showEssentialInfoSetupModal || showSignatureSetupModal || (!!page.props.appVersion?.unseen && !whatsNewDismissed)" />
      <template v-if="user?.isEmployee">
        <InstallAppCard />
        <InstallAppHelp />
      </template>

      <!-- Main -->
      <div class="flex min-w-0 flex-1 flex-col">
        <AdminTopbar
          :title="props.title"
          :context="activeGroupLabel"
          :user="user"
          :role-name="roleName"
          :chat-unread-count="chatUnreadCount"
          :sidebar-open="sidebarOpen"
          :scrolled="scrolled"
          @toggle-sidebar="toggleSidebar"
          @report-error="openReport()"
          @open-profile="showProfileModal = true"
        />

        <!-- Page Content -->
        <main id="main-content" ref="mainEl" tabindex="-1" class="min-w-0 flex-1 p-4 focus:outline-none md:p-6 lg:px-8 lg:py-7">
          <Transition name="page-fade" mode="out-in">
            <PageSkeleton v-if="isNavigating" key="skeleton" />
            <div v-else key="content" class="mx-auto w-full max-w-[1600px]"><EnforcementBanner /><slot /></div>
          </Transition>
        </main>
      </div>

      <StepUpModal />
      <ProfileEditModal :show="showProfileModal" @close="showProfileModal = false" />
      <SignatureSetupModal :show="showSignatureSetupModal" @close="showSignatureSetupModal = false" />
      <EmployeeIdSetupModal :show="showEmployeeIdSetupModal" @done="showEmployeeIdSetupModal = false" />
      <EssentialInfoSetupModal :show="showEssentialInfoSetupModal" :missing-fields="page.props.missingEssentialInfoFields || []" @done="showEssentialInfoSetupModal = false" />
      <ReportDateRangeModal
        :show="reportModal.show.value"
        :title="reportModal.title.value"
        :action="reportModal.action.value"
        :with-type="reportModal.withType.value"
        :type-value="reportModal.typeValue.value"
        @close="reportModal.close"
        @submit="reportModal.submit"
      />
    </div>
  </div>

  <SessionExpiredOverlay :show="sessionExpired" />

  <AppLoadingOverlay />

  <SosFloatingButton trigger-route="sos.trigger" @triggered="onSosTriggered" />

  <MeetingRecorderWidget />

  <NoticeQueueModal ref="noticeQueueModal" />

  <EmergencyBorderOverlay :active="hasActiveEmergency" />

  <SosResponderAlertModal v-if="hasPerm('sos.respond')" ref="sosResponderModal" />
  <EmergencyBorderOverlay v-if="hasPerm('sos.respond')" :active="hasActiveSosAlert" />

  <SosMyStatusModal ref="myStatusModal" />
</template>

<style scoped>
.page-fade-enter-active {
  transition: opacity 160ms ease, transform 160ms ease;
}
.page-fade-leave-active {
  transition: opacity 120ms ease;
}
.page-fade-enter-from {
  opacity: 0;
  transform: translateY(6px);
}
.page-fade-leave-to {
  opacity: 0;
}
@media (prefers-reduced-motion: reduce) {
  .page-fade-enter-from {
    transform: none;
  }
}
</style>
