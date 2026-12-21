<template>
  <Head title="Committees" />
  <AdminLayout title="Committees">
    <div class="space-y-6">

      <AppPageHeader title="Committees" subtitle="Committee catalog, per-term rosters, lifecycle, and ratings — all in one place.">
        <template #actions>
          <AppButton variant="secondary" as="link" :href="route('pm-committees.my')">
            <UserCircleIcon class="h-4 w-4" /> My Committees
          </AppButton>
          <AppButton v-if="canManageCatalog" @click="openCatalogModal('create')">
            <PlusIcon class="w-4 h-4" /> New Committee
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Flash -->
      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>
      <div v-if="Object.keys($page.props.errors ?? {}).length" class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-4 py-3 text-sm space-y-1">
        <p v-for="(msg, key) in $page.props.errors" :key="key">{{ msg }}</p>
      </div>

      <!-- ── Committee Catalog (single view — Assign Committee modal retired;
           membership is managed exclusively via each committee's own
           New/Edit modal below) ─────────────────────────────────────────── -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Total committees" :value="catalogStats.total" :hint="catalogStats.subs ? `${catalogStats.subs} sub-committees` : null" :icon="UserGroupIcon" tone="indigo" />
        <StatCard label="Active members" :value="catalogStats.members" hint="Distinct people incl. heads" :icon="UserCircleIcon" tone="green" />
        <StatCard label="Vacancies" :value="catalogStats.vacancies" hint="Open seats vs. max members" :icon="ExclamationTriangleIcon" :tone="catalogStats.vacancies > 0 ? 'amber' : 'slate'" />
        <StatCard label="Ending soon" :value="catalogStats.expiring" hint="Seasonal, within 30 days" :icon="CalendarDaysIcon" :tone="catalogStats.expiring > 0 ? 'red' : 'slate'" />
      </div>

      <AppFilterBar>
        <AppInput v-model="catalogSearch" placeholder="Search committees..." class="w-full sm:w-72" />
        <select v-model="scopeFilter"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400">
          <option value="all">All lifecycles</option>
          <option value="perpetual">Perpetual</option>
          <option value="school_year">School Year</option>
          <option value="seasonal">Seasonal</option>
        </select>
        <label class="flex items-center gap-1.5 text-sm text-slate-600 cursor-pointer">
          <input type="checkbox" v-model="vacancyOnly" class="rounded border-slate-300 text-indigo-600" />
          Has vacancies
        </label>
        <select v-model="fyFilter" @change="applyCatalogFilters"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400">
          <option v-for="y in fiscalYears" :key="y" :value="String(y)">FY {{ y }}</option>
          <option value="all">All years</option>
        </select>
        <select v-model="filters.term_id" @change="applyFilters"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option v-for="t in terms" :key="t.id" :value="t.id">
            {{ t.label }}{{ t.is_current ? ' (current)' : '' }}
          </option>
        </select>
        <label v-if="canManageCatalog" class="flex items-center gap-1.5 text-sm text-slate-600 cursor-pointer">
          <input type="checkbox" v-model="showRevokedFilter" @change="applyCatalogFilters" class="rounded border-slate-300 text-indigo-600" />
          Show revoked/amended
        </label>
        <span class="text-xs text-slate-500 sm:ml-auto">{{ filteredCatalog.length }} {{ filteredCatalog.length === 1 ? 'committee' : 'committees' }}</span>
      </AppFilterBar>

      <!-- card=false + manual shell: AppTable's own card wrapper is
           overflow-hidden (for the rounded-corner scroll clip), which
           clips this table's absolutely-positioned "More" action menu at
           the card boundary — it MOUNTS FINE but is rendered invisible
           past the edge. Managing the shell here instead keeps the same
           visual card while leaving overflow visible for the dropdown. -->
      <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70">
        <AppTable :card="false" :is-empty="paginatedCatalog.length === 0" :skeleton-cols="7">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Name</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Lifecycle</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Head</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Active This Term</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">SO / Issuance</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Plans</th>
            <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Actions</th>
          </tr>
        </template>

        <template v-for="committee in paginatedCatalog" :key="committee.id">
          <tr class="hover:bg-indigo-50/40" :class="{ 'opacity-60': committee.is_revoked }">
            <td class="px-4 py-3">
              <Link :href="route('pm-committees.show', committee.id)" class="font-medium text-slate-800 hover:text-indigo-600">{{ committee.name }}</Link>
              <div class="mt-1 flex flex-wrap items-center gap-1">
                <AppBadge :color="scopeBadge(committee.scope_type)">{{ scopeLabel(committee.scope_type) }}</AppBadge>
                <AppBadge :color="vacancyCount(committee) > 0 ? 'amber' : 'slate'">
                  {{ memberCount(committee) }}{{ committee.max_members ? '/' + committee.max_members : '' }} members
                </AppBadge>
                <AppBadge v-if="committee.sub_committees?.length" color="slate">Main ({{ committee.sub_committees.length }} sub)</AppBadge>
              </div>
            </td>
            <td class="px-4 py-3">
              <AppBadge :color="lifecycleBadge(committee)">{{ lifecycleLabel(committee) }}</AppBadge>
              <p v-if="committee.scope_type === 'seasonal' && committee.season_starts_at" class="text-xs text-slate-400 mt-1">
                {{ committee.season_starts_at }} → {{ committee.season_ends_at }}
              </p>
            </td>
            <td class="px-4 py-3 text-slate-700">{{ committee.head?.name ?? "—" }}</td>
            <td class="px-4 py-3 text-slate-700">{{ committee.active_assignment_count ?? 0 }}</td>
            <td class="px-4 py-3 text-slate-700 text-xs">
              <p v-if="committee.issuance">{{ committee.issuance.label }}</p>
              <p v-else-if="committee.so_number">SO {{ committee.so_number }}</p>
              <p v-else class="text-slate-400">—</p>
            </td>
            <td class="px-4 py-3 text-slate-700">{{ committee.work_distribution_plans?.length ?? 0 }}</td>
            <td class="px-4 py-3 text-center">
              <AppActionCell>
                <AppIconButton intent="go" label="View Task Board" :href="route('pm-committees.show', committee.id) + '?tab=board'" />
                <AppIconButton intent="edit" v-if="canManageCatalog && !committee.is_revoked" @click="openCatalogModal('edit', committee)" />
                <AppIconButton v-if="canManageCatalog && !committee.is_revoked" label="More" @click="toggleMenu($event, committee)"><EllipsisVerticalIcon class="w-4 h-4" /></AppIconButton>
              </AppActionCell>
            </td>
          </tr>
          <tr v-for="sub in committee.sub_committees" :key="'sub-' + sub.id"
            class="bg-slate-50/40 hover:bg-slate-50">
            <td class="px-4 py-3 pl-10 text-slate-600">
              <span class="text-slate-400 mr-1">└</span>
              {{ sub.name }}
              <span class="ml-1 text-xs italic text-slate-400">Sub-committee</span>
            </td>
            <td class="px-4 py-3"></td>
            <td class="px-4 py-3 text-slate-600 text-xs">{{ sub.head?.name ?? "—" }}</td>
            <td class="px-4 py-3 text-slate-600 text-xs">{{ sub.active_assignment_count ?? 0 }}</td>
            <td class="px-4 py-3 text-slate-400 text-xs">—</td>
            <td class="px-4 py-3 text-slate-400 text-xs">—</td>
            <td class="px-4 py-3 text-center">
              <AppActionCell>
                <AppIconButton intent="go" label="View Task Board" :href="route('pm-committees.show', sub.id) + '?tab=board'" />
              </AppActionCell>
            </td>
          </tr>
        </template>

        <template #empty>
          <EmptyState title="No committees found" />
        </template>

        <template #footer>
          <PaginationControl
            :current-page="catalogPage"
            :total-pages="totalCatalogPages"
            @prev="catalogPage--"
            @next="catalogPage++"
            @page="catalogPage = $event" :per-page="PER_PAGE" :total="filtered.length" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; catalogPage = 1"
          />
        </template>
        </AppTable>
      </div>

      <!-- Single Teleported "More" menu for the catalog table — rendered
           into <body> instead of inside the table cell so no scroll/card
           overflow ancestor can ever clip it, and positioned per-click from
           the triggering button's own bounding rect (a proper datatable
           row-menu pattern; the previous absolute-inside-<td> version was
           clipped by AppTable's overflow-x-auto scroll container). -->
      <Teleport to="body">
        <div v-if="openMenuCommittee" v-click-outside="closeMenu"
          class="fixed z-50 w-44 rounded-lg border border-slate-200 bg-white shadow-lg py-1 text-sm"
          :style="{ top: menuPosition.top + 'px', left: menuPosition.left + 'px' }">
          <button class="w-full text-left px-3 py-2 hover:bg-slate-50" @click="openExportMenu(openMenuCommittee); closeMenu()">Export Roster</button>
          <button class="w-full text-left px-3 py-2 hover:bg-slate-50" @click="openCarryOverModal(openMenuCommittee); closeMenu()">Carry over</button>
          <button class="w-full text-left px-3 py-2 hover:bg-slate-50 text-amber-600" @click="openAmendModal(openMenuCommittee); closeMenu()">Amend</button>
          <button class="w-full text-left px-3 py-2 hover:bg-slate-50 text-danger-600" @click="openRevokeModal(openMenuCommittee); closeMenu()">Revoke</button>
          <button class="w-full text-left px-3 py-2 hover:bg-slate-50 text-danger-600" @click="deleteCatalogCommittee(openMenuCommittee); closeMenu()">Delete</button>
        </div>
      </Teleport>

      <!-- ── Cross-committee assignments (read-only, filterable — admin
           visibility across every committee/term at a glance; editing a
           person's membership happens via that committee's own modal) ── -->
      <div v-if="canManage">
        <button type="button" @click="showAssignmentsPanel = !showAssignmentsPanel"
          class="flex items-center gap-2 text-sm font-semibold text-slate-600 hover:text-slate-800">
          <ChevronRightIcon class="h-4 w-4 transition-transform" :class="{ 'rotate-90': showAssignmentsPanel }" />
          All Assignments ({{ filtered.length }})
        </button>

        <div v-if="showAssignmentsPanel" class="mt-3 space-y-3">
          <AppFilterBar>
            <div class="w-56">
              <AppInput v-model="search" type="text" placeholder="Search faculty or committee…" />
            </div>
            <select v-model="filters.faculty_id" @change="applyFilters"
              class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
              <option :value="null">All Faculty</option>
              <option v-for="f in faculty" :key="f.id" :value="f.id">{{ f.name }}</option>
            </select>
          </AppFilterBar>

          <AppTable :is-empty="displayed.length === 0" :skeleton-cols="5">
            <template #head>
              <tr>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Faculty</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Committee</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Role</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Units</th>
                <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Status</th>
              </tr>
            </template>

            <tr v-for="a in displayed" :key="a.id" class="hover:bg-slate-50/50">
              <td class="px-4 py-3 font-medium text-slate-800">{{ a.faculty?.name ?? '—' }}</td>
              <td class="px-4 py-3">
                <p v-if="getParentName(a)" class="text-xs text-indigo-500 font-medium">{{ getParentName(a) }} ›</p>
                <Link v-if="a.committee_id" :href="route('pm-committees.show', a.committee_id)" class="text-slate-800 hover:text-indigo-600">{{ a.committee_name }}</Link>
                <span v-else class="text-slate-800">{{ a.committee_name }}</span>
              </td>
              <td class="px-4 py-3 text-center">
                <AppBadge :color="roleBadge(a.role)">
                  <StarIcon v-if="a.is_chairperson" class="h-3 w-3" />
                  {{ roleLabel(a.role) }}
                </AppBadge>
              </td>
              <td class="px-4 py-3 text-center font-semibold text-slate-700">{{ a.load_units }}</td>
              <td class="px-4 py-3 text-center">
                <AppBadge :color="statusBadge(a.status)">{{ a.status }}</AppBadge>
              </td>
            </tr>

            <template #empty>
              <EmptyState title="No committee assignments found" :icon="UserGroupIcon" />
            </template>

            <template #footer>
              <PaginationControl
                :current-page="page"
                :total-pages="totalPages"
                :total="filtered.length"
                @prev="page--"
                @next="page++"
                @page="page = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; page = 1"
              />
            </template>
          </AppTable>
        </div>
      </div>
    </div>

    <!-- Create / Edit / Amend Catalog Committee Modal -->
    <AppModal :show="showCatalogModal" :title="catalogModalTitle" size="2xl" @close="closeCatalogModal">
      <form @submit.prevent="submitCatalogCommittee" class="space-y-4">
        <AppInput v-model="catalogForm.name" label="Name" required />

        <AppSelect v-model="catalogForm.head_id" :label="catalogForm.has_subcommittees ? 'Main Chairperson' : 'Committee Head'" placeholder="— None —">
          <option v-for="u in users" :key="u.id" :value="u.id">
            {{ u.name }}<span v-if="u.position"> ({{ u.position }})</span>
          </option>
        </AppSelect>

        <AppTextarea v-model="catalogForm.description" label="Description" :rows="2" />

        <AppInput v-model.number="catalogForm.max_members" type="number" min="1" label="Max Members (optional)"
          placeholder="Leave blank for unlimited — used for vacancy alerts" />

        <!-- Lifecycle / Scope -->
        <div class="border border-slate-100 rounded-lg p-3 space-y-3">
          <label class="block text-xs font-medium text-slate-600">Lifecycle</label>
          <div class="flex gap-2">
            <AppButton type="button" size="sm" :variant="catalogForm.scope_type === 'perpetual' ? 'primary' : 'secondary'" @click="catalogForm.scope_type = 'perpetual'">Perpetual</AppButton>
            <AppButton type="button" size="sm" :variant="catalogForm.scope_type === 'school_year' ? 'primary' : 'secondary'" @click="catalogForm.scope_type = 'school_year'">School Year</AppButton>
            <AppButton type="button" size="sm" :variant="catalogForm.scope_type === 'seasonal' ? 'primary' : 'secondary'" @click="catalogForm.scope_type = 'seasonal'">Seasonal</AppButton>
          </div>
          <p class="text-xs text-slate-400">
            Perpetual: active until explicitly revoked/amended. School Year: tied to one SY. Seasonal: explicit start/end window (e.g. Foundation Week).
          </p>

          <AppSelect v-if="catalogForm.scope_type === 'school_year'" v-model="catalogForm.school_year_id" label="School Year">
            <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">{{ sy.name }}</option>
          </AppSelect>

          <div v-if="catalogForm.scope_type === 'seasonal'" class="grid grid-cols-2 gap-3">
            <AppInput v-model="catalogForm.season_starts_at" type="date" label="Season Start" />
            <AppInput v-model="catalogForm.season_ends_at" type="date" label="Season End" />
          </div>
        </div>

        <!-- SO Number / Issuance -->
        <div class="border border-slate-100 rounded-lg p-3 space-y-2">
          <label class="block text-xs font-medium text-slate-600">Special/Office Order</label>
          <div class="relative">
            <AppInput v-model="issuanceSearch" placeholder="Search issuances by title / control no…" @input="searchIssuances" />
            <div v-if="issuanceResults.length" class="absolute z-10 mt-1 w-full rounded-lg border border-slate-200 bg-white shadow-lg max-h-48 overflow-y-auto">
              <button v-for="opt in issuanceResults" :key="opt.id" type="button"
                class="w-full text-left px-3 py-2 text-sm hover:bg-slate-50"
                @click="selectIssuance(opt)">{{ opt.label }}</button>
            </div>
          </div>
          <p v-if="catalogForm.issuance_id" class="text-xs text-indigo-600">
            Linked: {{ selectedIssuanceLabel }}
            <button type="button" class="ml-2 text-slate-400 hover:text-danger-600" @click="clearIssuance">✕</button>
          </p>
          <AppInput v-model="catalogForm.so_number" label="SO Number (fallback, if not in Issuance module)" placeholder="e.g. SO 2026-014" />
        </div>

        <!-- Load conflict warning banner -->
        <div v-if="loadConflictWarning" class="bg-amber-50 border border-amber-200 text-amber-700 rounded-lg px-4 py-3 text-sm flex items-start gap-2">
          <ExclamationTriangleIcon class="h-4 w-4 shrink-0 mt-0.5" />
          <span>{{ loadConflictWarning }}</span>
        </div>

        <!-- Structure Toggle -->
        <div>
          <label class="app-label">Committee Structure</label>
          <div class="flex gap-2">
            <AppButton type="button" size="sm" :variant="!catalogForm.has_subcommittees ? 'primary' : 'secondary'" @click="catalogForm.has_subcommittees = false">Simple Committee</AppButton>
            <AppButton type="button" size="sm" :variant="catalogForm.has_subcommittees ? 'primary' : 'secondary'" @click="catalogForm.has_subcommittees = true">Main Committee (with Sub-committees)</AppButton>
          </div>
        </div>

        <!-- Default Load Units — the rate a member's load_units is pre-filled
             with when assigned to this committee via Faculty Loading (a
             member's own load can still be overridden individually above).
             A value of 0 (default) means this committee carries no unit
             load and its members surface as Support Functions on IPCR. -->
        <div class="grid grid-cols-2 gap-3">
          <AppInput v-model.number="catalogForm.chairperson_load_units" type="number" step="0.25" min="0" max="5"
            label="Chairperson Load Units" placeholder="0" />
          <AppInput v-model.number="catalogForm.member_load_units" type="number" step="0.25" min="0" max="5"
            label="Member Load Units" placeholder="0" />
        </div>

        <!-- WDP Plans (always at main committee level) -->
        <div>
          <label class="app-label">Tagged Work Distribution Plans</label>
          <AppInput v-model="catalogPlanSearch" placeholder="Search plans by text or #id..." class="mb-2" />
          <div class="border border-slate-200 rounded-lg p-2 max-h-40 overflow-y-auto space-y-1 text-sm">
            <div v-for="p in filteredCatalogPlans" :key="p.id" class="flex items-start gap-2">
              <input type="checkbox" :value="p.id" :checked="catalogForm.plan_ids.includes(p.id)"
                @change="toggleCatalogPlan(p.id)" class="mt-0.5 rounded border-slate-300" />
              <span class="text-slate-700">{{ p.success_indicator }}
                <span v-if="p.rated_by" class="text-slate-400 text-xs">({{ p.rated_by }})</span>
                <span v-if="p.id === defaultPlanId" class="ml-1 rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700">Default</span>
              </span>
            </div>
            <p v-if="!filteredCatalogPlans.length" class="text-slate-400 text-xs px-1">
              {{ catalogPlanSearch ? 'No plans match your search.' : 'No plans available.' }}
            </p>
          </div>
          <p class="text-xs text-slate-400 mt-1">{{ catalogForm.plan_ids.length }} plan(s) selected</p>
        </div>

        <!-- Simple: Members (role + load-unit override captured here now —
             this is the ONLY place membership/role/load is set; the retired
             Assign Committee modal is not coming back) -->
        <div v-if="!catalogForm.has_subcommittees">
          <label class="app-label">Members</label>
          <AppInput v-model="catalogMemberSearch" placeholder="Search members..." class="mb-2" />
          <div class="border border-slate-200 rounded-lg p-2 max-h-64 overflow-y-auto space-y-2 text-sm">
            <div v-for="u in filteredCatalogUsers" :key="u.id" class="flex items-start gap-2">
              <input type="checkbox" :value="u.id" :checked="catalogForm.member_ids.includes(u.id)"
                @change="toggleCatalogMember(u.id)" class="mt-1 rounded border-slate-300" />
              <div class="flex-1">
                <span class="text-slate-700">{{ u.name }}<span v-if="u.position" class="text-slate-400"> ({{ u.position }})</span></span>
                <span v-if="u.id === catalogForm.head_id" class="ml-1 text-xs text-amber-600 font-medium">(Chairperson — set via Head above)</span>
                <div v-if="catalogForm.member_ids.includes(u.id) && u.id !== catalogForm.head_id" class="mt-1 flex gap-2 items-center">
                  <select v-model="catalogForm.member_roles[u.id]" @change="checkLoadConflict(u.id)"
                    class="text-xs rounded border border-slate-200 px-2 py-1">
                    <option value="member">Member</option>
                    <option value="secretary">Secretary</option>
                    <option value="co_chair">Co-Chairperson</option>
                  </select>
                  <input v-model="catalogForm.member_load_overrides[u.id]" @change="checkLoadConflict(u.id)"
                    type="number" step="0.25" min="0" max="5" placeholder="default"
                    class="w-20 text-xs rounded border border-slate-200 px-2 py-1" title="Load unit override" />
                  <input v-model="catalogForm.member_tasks[u.id]"
                    type="text" placeholder="Task / Role..."
                    class="flex-1 rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-400" />
                </div>
              </div>
            </div>
            <p v-if="!filteredCatalogUsers.length" class="text-slate-400 text-xs px-1">No members match.</p>
          </div>
          <p class="text-xs text-slate-400 mt-1">{{ catalogForm.member_ids.length }} member(s) selected</p>
        </div>

        <!-- Main: Sub-committees -->
        <div v-else>
          <div class="flex items-center justify-between mb-2">
            <label class="block text-xs font-medium text-slate-600">Sub-committees</label>
            <button type="button" @click="addCatalogSubCommittee"
              class="inline-flex items-center gap-1 text-xs text-indigo-600 hover:text-indigo-800 font-medium">
              <PlusIcon class="w-3 h-3" /> Add Sub-committee
            </button>
          </div>
          <p class="text-xs text-slate-400 mb-2">
            Sub-committees inherit this committee's load units — Chairperson {{ catalogForm.chairperson_load_units || 0 }}, Member {{ catalogForm.member_load_units || 0 }}. Set them above; no separate load-unit entry per sub-committee.
          </p>
          <p v-if="catalogForm.sub_committees.length === 0" class="text-xs text-slate-400 border border-dashed border-slate-200 rounded-lg p-4 text-center">
            No sub-committees yet. Click "Add Sub-committee" to create one.
          </p>
          <div v-for="(sub, idx) in catalogForm.sub_committees" :key="idx"
            class="border border-slate-200 rounded-lg p-4 space-y-3 mb-3">
            <div class="flex items-center justify-between">
              <span class="text-xs font-semibold text-slate-600">Sub-committee {{ idx + 1 }}</span>
              <button type="button" @click="removeCatalogSubCommittee(idx)"
                class="text-xs text-danger-600 hover:text-danger-700">Remove</button>
            </div>
            <AppInput v-model="sub.name" label="Name" required />
            <AppSelect v-model="sub.head_id" label="Head" placeholder="— None —">
              <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
            </AppSelect>
            <div>
              <label class="app-label">Members</label>
              <AppInput v-model="sub.memberSearch" placeholder="Search members..." class="mb-2" />
              <div class="border border-slate-100 rounded-lg p-2 max-h-40 overflow-y-auto space-y-1 text-sm">
                <div v-for="u in filteredCatalogSubUsers(sub)" :key="u.id" class="flex items-start gap-2">
                  <input type="checkbox" :checked="sub.member_ids.includes(u.id)"
                    @change="toggleCatalogSubMember(idx, u.id)" class="mt-1 rounded border-slate-300" />
                  <div class="flex-1">
                    <span class="text-slate-700 text-xs">{{ u.name }}</span>
                    <div v-if="sub.member_ids.includes(u.id)" class="mt-1 flex gap-2 items-center">
                      <select v-model="sub.member_roles[u.id]" class="text-xs rounded border border-slate-200 px-1 py-0.5">
                        <option value="member">Member</option>
                        <option value="secretary">Secretary</option>
                        <option value="co_chair">Co-Chair</option>
                      </select>
                      <input v-model="sub.member_load_overrides[u.id]" type="number" step="0.25" min="0" max="5" placeholder="default"
                        class="w-16 text-xs rounded border border-slate-200 px-1 py-0.5" />
                      <input v-model="sub.member_tasks[u.id]" type="text" placeholder="Task..."
                        class="flex-1 rounded border border-slate-200 bg-white px-2 py-1 text-xs focus:outline-none focus:ring-1 focus:ring-indigo-500" />
                    </div>
                  </div>
                </div>
              </div>
              <p class="text-xs text-slate-400 mt-1">{{ sub.member_ids.length }} member(s)</p>
            </div>
          </div>
        </div>

        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <AppButton type="button" variant="secondary" @click="closeCatalogModal">Cancel</AppButton>
          <AppButton type="submit" :loading="catalogIsSubmitting" :disabled="catalogIsSubmitting">{{ catalogIsSubmitting ? 'Saving…' : (catalogModalMode === 'amend' ? 'Amend' : 'Save') }}</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Revoke Modal -->
    <AppModal :show="showRevokeModal" title="Revoke Committee" size="md" @close="showRevokeModal = false">
      <div class="space-y-3">
        <p class="text-sm text-slate-600">
          Revoking <strong>{{ revokeTarget?.name }}</strong> ends its lifecycle immediately — every active member this term
          is deactivated and notified. This does not delete history.
        </p>
        <AppTextarea v-model="revokeReason" label="Reason (optional)" :rows="3" />
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showRevokeModal = false">Cancel</AppButton>
        <AppButton variant="danger" :loading="revokeSubmitting" @click="submitRevoke">Revoke</AppButton>
      </template>
    </AppModal>

    <!-- Carry Over Modal -->
    <AppModal :show="showCarryModal" title="Carry over committee" size="md" @close="showCarryModal = false">
      <form v-if="carryTarget" @submit.prevent="submitCarryOver" class="space-y-4">
        <p class="text-sm text-slate-600">Create a new version of <strong>{{ carryTarget.name }}</strong> for the next period.</p>
        <AppInput v-model.number="carryForm.fiscal_year" type="number" label="Fiscal year" required />
        <AppInput v-model="carryForm.name" label="New name (optional)" :placeholder="carryTarget.name" />
        <AppSelect v-if="carryTarget.scope_type === 'school_year'" v-model="carryForm.school_year_id" label="School Year" placeholder="— Select —" required>
          <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">{{ sy.name }}</option>
        </AppSelect>
        <div v-if="carryTarget.scope_type === 'seasonal'" class="grid grid-cols-2 gap-3">
          <AppInput v-model="carryForm.season_starts_at" type="date" label="Season Start" required />
          <AppInput v-model="carryForm.season_ends_at" type="date" label="Season End" required />
        </div>
        <label class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
          <input type="checkbox" v-model="carryForm.copy_members" class="rounded border-slate-300 text-indigo-600" />
          Copy members
        </label>
        <div>
          <label class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
            <input type="checkbox" v-model="carryForm.revoke_previous" class="rounded border-slate-300 text-indigo-600" />
            Revoke the previous committee
          </label>
          <p class="mt-1 pl-6 text-xs text-slate-400">Prevents the same people's load being counted twice.</p>
        </div>
        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <AppButton type="button" variant="secondary" @click="showCarryModal = false">Cancel</AppButton>
          <AppButton type="submit" :loading="carrySubmitting" :disabled="carrySubmitting || !carryValid">Carry over</AppButton>
        </div>
      </form>
    </AppModal>

    <!-- Export Menu Modal -->
    <AppModal :show="showExportModal" title="Export Roster" size="sm" @close="showExportModal = false">
      <div class="space-y-3">
        <p class="text-sm text-slate-600">Export the current term's active roster for <strong>{{ exportTarget?.name }}</strong>.</p>
        <div class="flex gap-2">
          <AppButton as="a" :href="route('pm-committees.catalog.export.pdf', exportTarget?.id) + (filters.term_id ? '?term_id=' + filters.term_id : '')" target="_blank">
            <DocumentIcon class="h-4 w-4" /> PDF
          </AppButton>
          <AppButton as="a" variant="secondary" :href="route('pm-committees.catalog.export.excel', exportTarget?.id) + (filters.term_id ? '?term_id=' + filters.term_id : '')">
            <TableCellsIcon class="h-4 w-4" /> Excel
          </AppButton>
        </div>
      </div>
    </AppModal>

  </AdminLayout>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import StatCard from '@/Components/Committee/StatCard.vue'
import { scopeBadge, scopeLabel } from '@/Composables/useCommitteeUi.js'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { useSubmit } from '@/Composables/useSubmit'
import axios from 'axios'
import {
  ArrowRightIcon, CalendarDaysIcon, CheckCircleIcon, ChevronRightIcon, DocumentIcon,
  EllipsisVerticalIcon, ExclamationTriangleIcon, PencilSquareIcon,
  PlusIcon, StarIcon, TableCellsIcon, UserCircleIcon, UserGroupIcon,
} from '@heroicons/vue/24/outline'
import AppActionCell from '@/Components/AppActionCell.vue'

const props = defineProps({
  assignments: { type: Array,  default: () => [] },
  terms:       { type: Array,  default: () => [] },
  faculty:     { type: Array,  default: () => [] },
  committees:  { type: Array,  default: () => [] },
  catalog:     { type: Array,  default: () => [] },
  plans:       { type: Array,  default: () => [] },
  defaultPlanId: { type: Number, default: null },
  currentTerm: { type: Object, default: null },
  filters:     { type: Object, default: () => ({}) },
  users:       { type: Array,  default: () => [] },
  authUser:    { type: Object, default: null },
  canManage:   { type: Boolean, default: false },
  canManageCatalog: { type: Boolean, default: false },
  fiscalYears: { type: Array, default: () => [] },
  selectedFiscalYear: { type: [String, Number], default: "" },
  currentFiscalYear: { type: Number, default: null },
  schoolYears: { type: Array, default: () => [] },
  showRevoked: { type: Boolean, default: false },
})

const roles = [
  { value: 'member',      label: 'Member' },
  { value: 'secretary',   label: 'Secretary' },
  { value: 'co_chair',    label: 'Co-Chairperson' },
  { value: 'chairperson', label: 'Chairperson' },
]

const showAssignmentsPanel = ref(false)
const openMenuCommittee = ref(null)
const menuPosition = ref({ top: 0, left: 0 })
function toggleMenu(event, committee) {
  if (openMenuCommittee.value?.id === committee.id) {
    openMenuCommittee.value = null
    return
  }
  const rect = event.currentTarget.getBoundingClientRect()
  // Menu is 176px wide (w-44); right-align it under the button, same as
  // the previous absolute right-0 positioning, but clamp so it never
  // renders off the left edge of the viewport.
  const menuWidth = 176
  menuPosition.value = {
    top: rect.bottom + 4,
    left: Math.max(8, rect.right - menuWidth),
  }
  openMenuCommittee.value = committee
}
function closeMenu() { openMenuCommittee.value = null }

// ── Assignments panel: filters + search + pagination ──────────────────────
const search = ref('')
const page   = ref(1)
const PER_PAGE = ref(15)

const filters = reactive({
  term_id:    props.filters.term_id    ?? props.currentTerm?.id ?? null,
  faculty_id: props.filters.faculty_id ?? null,
})

watch(search, () => { page.value = 1 })

function applyFilters() {
  router.get(route('pm-committees.index'), { ...filters, fiscal_year: fyFilter.value, show_revoked: showRevokedFilter.value }, { preserveState: true })
}

const filtered = computed(() => {
  const q = search.value.toLowerCase()
  if (!q) return props.assignments
  return props.assignments.filter(a =>
    a.faculty?.name?.toLowerCase().includes(q) ||
    a.committee_name?.toLowerCase().includes(q)
  )
})

const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const displayed  = computed(() => {
  const s = (page.value - 1) * PER_PAGE.value
  return filtered.value.slice(s, s + PER_PAGE.value)
})

function getParentName(assignment) {
  const parentId = assignment.committee?.parent_committee_id
  if (!parentId) return null
  return props.committees.find(c => c.id === parentId)?.name ?? null
}

function roleBadge(role) {
  return { chairperson: 'amber', co_chair: 'amber', secretary: 'blue', member: 'slate' }[role] ?? 'slate'
}
function roleLabel(role) { return roles.find(r => r.value === role)?.label ?? role }
function statusBadge(status) { return { active: 'green', inactive: 'slate' }[status] ?? 'slate' }

function lifecycleBadge(committee) {
  if (committee.is_revoked) return 'red'
  return { perpetual: 'green', school_year: 'blue', seasonal: 'amber' }[committee.scope_type] ?? 'slate'
}
function lifecycleLabel(committee) {
  if (committee.is_revoked) return committee.amended_into ? 'Amended' : 'Revoked'
  return { perpetual: 'Perpetual', school_year: 'School Year', seasonal: 'Seasonal' }[committee.scope_type] ?? committee.scope_type
}

// ── Catalog tab ─────────────────────────────────────────────────────────
const { isSubmitting: catalogIsSubmitting, submit: catalogSubmit } = useSubmit()

const fyFilter = ref(String(props.selectedFiscalYear ?? ""))
const showRevokedFilter = ref(props.showRevoked)
const applyCatalogFilters = () => {
  router.get(route("pm-committees.index"), { fiscal_year: fyFilter.value, show_revoked: showRevokedFilter.value, term_id: filters.term_id }, { preserveState: true, preserveScroll: true })
}

const catalogSearch = ref("")
const scopeFilter = ref('all')
const vacancyOnly = ref(false)
const catalogPage = ref(1)
const CATALOG_PER_PAGE = 10

watch([catalogSearch, scopeFilter, vacancyOnly], () => { catalogPage.value = 1 })

// Distinct members of a committee including its head.
function memberCount(c) {
  const ids = new Set((c.members ?? []).map(m => m.id))
  const headId = c.head_id ?? c.head?.id
  if (headId) ids.add(headId)
  return ids.size
}
function vacancyCount(c) {
  if (c.is_revoked || !c.max_members || c.max_members <= 0) return 0
  return Math.max(0, c.max_members - memberCount(c))
}

const catalogStats = computed(() => {
  const active = props.catalog.filter(c => !c.is_revoked)
  const now = new Date()
  const limit = new Date(now.getTime() + 30 * 86400000)
  return {
    total: active.length,
    subs: active.reduce((n, c) => n + (c.sub_committees?.length ?? 0), 0),
    members: active.reduce((n, c) => n + memberCount(c), 0),
    vacancies: active.reduce((n, c) => n + vacancyCount(c), 0),
    expiring: active.filter(c => {
      if (c.scope_type !== 'seasonal' || !c.season_ends_at) return false
      const end = new Date(c.season_ends_at + 'T23:59:59')
      return end >= now && end <= limit
    }).length,
  }
})

// ── Carry over ──────────────────────────────────────────────────────────
const showCarryModal = ref(false)
const carryTarget = ref(null)
const carrySubmitting = ref(false)
const carryForm = reactive({
  fiscal_year: null, name: '', copy_members: true, revoke_previous: false,
  school_year_id: null, season_starts_at: '', season_ends_at: '',
})
function openCarryOverModal(committee) {
  const sel = Number(props.selectedFiscalYear)
  carryTarget.value = committee
  Object.assign(carryForm, {
    fiscal_year: Number.isFinite(sel) && sel > 0 ? sel + 1 : (props.currentFiscalYear ?? new Date().getFullYear()) + 1,
    name: '', copy_members: true, revoke_previous: false,
    school_year_id: null, season_starts_at: '', season_ends_at: '',
  })
  showCarryModal.value = true
}
const carryValid = computed(() => {
  if (!carryTarget.value || !carryForm.fiscal_year) return false
  if (carryTarget.value.scope_type === 'school_year') return !!carryForm.school_year_id
  if (carryTarget.value.scope_type === 'seasonal') return !!carryForm.season_starts_at && !!carryForm.season_ends_at
  return true
})
function submitCarryOver() {
  if (!carryValid.value) return
  const scope = carryTarget.value.scope_type
  const payload = {
    fiscal_year: Number(carryForm.fiscal_year),
    name: carryForm.name || null,
    copy_members: carryForm.copy_members,
    revoke_previous: carryForm.revoke_previous,
  }
  if (scope === 'school_year') payload.school_year_id = carryForm.school_year_id
  if (scope === 'seasonal') {
    payload.season_starts_at = carryForm.season_starts_at
    payload.season_ends_at = carryForm.season_ends_at
  }
  carrySubmitting.value = true
  router.post(route('pm-committees.catalog.carry-over', carryTarget.value.id), payload, {
    onSuccess: () => { showCarryModal.value = false },
    onFinish: () => { carrySubmitting.value = false },
  })
}

const filteredCatalog = computed(() => {
  const q = catalogSearch.value.toLowerCase()
  return props.catalog.filter(c => {
    if (!c.name?.toLowerCase().includes(q)) return false
    if (scopeFilter.value !== 'all' && c.scope_type !== scopeFilter.value) return false
    if (vacancyOnly.value && (c.is_revoked || vacancyCount(c) <= 0)) return false
    return true
  })
})
const paginatedCatalog = computed(() => {
  const start = (catalogPage.value - 1) * CATALOG_PER_PAGE
  return filteredCatalog.value.slice(start, start + CATALOG_PER_PAGE)
})
const totalCatalogPages = computed(() => Math.max(1, Math.ceil(filteredCatalog.value.length / CATALOG_PER_PAGE)))

const showCatalogModal = ref(false)
const catalogModalMode = ref("create") // create | edit | amend
const catalogMemberSearch = ref("")
const catalogPlanSearch = ref("")
const amendSourceId = ref(null)

const catalogModalTitle = computed(() => ({
  create: 'New Committee',
  edit: 'Edit Committee',
  amend: 'Amend Committee (creates a new version)',
}[catalogModalMode.value]))

const emptyCatalogSubCommittee = () => ({ id: null, name: '', head_id: '', member_ids: [], member_tasks: {}, member_roles: {}, member_load_overrides: {}, memberSearch: '' })

const emptyCatalogForm = () => ({
  id: null,
  name: "",
  head_id: "",
  description: "",
  fiscal_year: props.currentFiscalYear ?? null,
  max_members: null,
  scope_type: 'perpetual',
  school_year_id: null,
  season_starts_at: '',
  season_ends_at: '',
  so_number: '',
  issuance_id: null,
  chairperson_load_units: 0,
  member_load_units: 0,
  has_subcommittees: false,
  member_ids: [],
  member_tasks: {},
  member_roles: {},
  member_load_overrides: {},
  plan_ids: [],
  sub_committees: [],
})

const catalogForm = ref(emptyCatalogForm())
const selectedIssuanceLabel = ref('')

const filteredCatalogUsers = computed(() => {
  const q = catalogMemberSearch.value.toLowerCase()
  if (!q) return props.users
  return props.users.filter(u => u.name.toLowerCase().includes(q))
})

const filteredCatalogSubUsers = (sub) => {
  const q = (sub.memberSearch || '').toLowerCase()
  if (!q) return props.users
  return props.users.filter(u => u.name.toLowerCase().includes(q))
}

// The default plan sits first so it is never lost among the long alphabetical list; search matches the text or "#id".
const filteredCatalogPlans = computed(() => {
  // Runs of spaces are ignored on both sides: plan #2193 is stored as "100%  reports" with two spaces.
  const squash = (t) => String(t ?? '').toLowerCase().replace(/\s+/g, ' ').trim()
  const q = squash(catalogPlanSearch.value).replace(/^#/, '')
  const matches = !q
    ? props.plans
    : props.plans.filter(p => squash(p.success_indicator).includes(q) || String(p.id) === q)
  const first = matches.filter(p => p.id === props.defaultPlanId)
  return first.length ? [...first, ...matches.filter(p => p.id !== props.defaultPlanId)] : matches
})

const openCatalogModal = (mode, committee = null) => {
  catalogModalMode.value = mode
  showCatalogModal.value = true
  catalogMemberSearch.value = ''
  catalogPlanSearch.value = ''
  issuanceSearch.value = ''
  issuanceResults.value = []
  loadConflictWarning.value = ''
  amendSourceId.value = null

  if (committee && (mode === "edit" || mode === "amend")) {
    if (mode === 'amend') amendSourceId.value = committee.id

    const memberTasks = {}, memberRoles = {}, memberLoadOverrides = {}
    committee.members?.forEach(m => {
      memberTasks[m.id] = m.pivot?.task ?? ""
      memberRoles[m.id] = m.pivot?.role ?? 'member'
      memberLoadOverrides[m.id] = m.pivot?.load_units_override ?? ''
    })
    const hasSubs = (committee.sub_committees?.length ?? 0) > 0
    catalogForm.value = {
      id: mode === 'edit' ? committee.id : null,
      name: committee.name ?? "",
      head_id: committee.head_id ?? "",
      description: committee.description ?? "",
      fiscal_year: committee.fiscal_year ?? null,
      max_members: committee.max_members ?? null,
      scope_type: committee.scope_type ?? 'perpetual',
      school_year_id: committee.school_year_id ?? null,
      season_starts_at: committee.season_starts_at ?? '',
      season_ends_at: committee.season_ends_at ?? '',
      so_number: committee.so_number ?? '',
      issuance_id: committee.issuance_id ?? null,
      chairperson_load_units: committee.chairperson_load_units ?? 0,
      member_load_units: committee.member_load_units ?? 0,
      has_subcommittees: hasSubs,
      member_ids: hasSubs ? [] : (committee.members?.map(m => m.id) ?? []),
      member_tasks: hasSubs ? {} : memberTasks,
      member_roles: hasSubs ? {} : memberRoles,
      member_load_overrides: hasSubs ? {} : memberLoadOverrides,
      plan_ids: committee.work_distribution_plans?.map(p => p.id) ?? [],
      sub_committees: hasSubs ? committee.sub_committees.map(sub => {
        const subTasks = {}, subRoles = {}, subOverrides = {}
        sub.members?.forEach(m => {
          subTasks[m.id] = m.pivot?.task ?? ""
          subRoles[m.id] = m.pivot?.role ?? 'member'
          subOverrides[m.id] = m.pivot?.load_units_override ?? ''
        })
        return {
          id: mode === 'edit' ? sub.id : null,
          name: sub.name,
          head_id: sub.head_id ?? '',
          member_ids: sub.members?.map(m => m.id) ?? [],
          member_tasks: subTasks,
          member_roles: subRoles,
          member_load_overrides: subOverrides,
          memberSearch: '',
        }
      }) : [],
    }
    selectedIssuanceLabel.value = committee.issuance?.label ?? ''
  } else {
    catalogForm.value = emptyCatalogForm()
    // A new committee starts with the default plan ticked; it can still be unticked.
    if (props.defaultPlanId) catalogForm.value.plan_ids = [props.defaultPlanId]
    selectedIssuanceLabel.value = ''
  }
}

const closeCatalogModal = () => { showCatalogModal.value = false }

const toggleCatalogMember = (userId) => {
  const idx = catalogForm.value.member_ids.indexOf(userId)
  if (idx === -1) {
    catalogForm.value.member_ids.push(userId)
    if (!catalogForm.value.member_roles[userId]) catalogForm.value.member_roles[userId] = 'member'
  } else {
    catalogForm.value.member_ids.splice(idx, 1)
    delete catalogForm.value.member_tasks[userId]
    delete catalogForm.value.member_roles[userId]
    delete catalogForm.value.member_load_overrides[userId]
  }
}

const toggleCatalogSubMember = (subIdx, userId) => {
  const sub = catalogForm.value.sub_committees[subIdx]
  const idx = sub.member_ids.indexOf(userId)
  if (idx === -1) {
    sub.member_ids.push(userId)
    if (!sub.member_roles[userId]) sub.member_roles[userId] = 'member'
  } else {
    sub.member_ids.splice(idx, 1)
    delete sub.member_tasks[userId]
    delete sub.member_roles[userId]
    delete sub.member_load_overrides[userId]
  }
}

const toggleCatalogPlan = (planId) => {
  const idx = catalogForm.value.plan_ids.indexOf(planId)
  if (idx === -1) catalogForm.value.plan_ids.push(planId)
  else catalogForm.value.plan_ids.splice(idx, 1)
}

const addCatalogSubCommittee = () => catalogForm.value.sub_committees.push(emptyCatalogSubCommittee())
const removeCatalogSubCommittee = (idx) => catalogForm.value.sub_committees.splice(idx, 1)

// ── Issuance picker ─────────────────────────────────────────────────────
const issuanceSearch = ref('')
const issuanceResults = ref([])
let issuanceDebounce = null
function searchIssuances() {
  clearTimeout(issuanceDebounce)
  issuanceDebounce = setTimeout(async () => {
    if (!issuanceSearch.value.trim()) { issuanceResults.value = []; return }
    const { data } = await axios.get(route('pm-committees.search-issuances'), { params: { q: issuanceSearch.value } })
    issuanceResults.value = data
  }, 250)
}
function selectIssuance(opt) {
  catalogForm.value.issuance_id = opt.id
  selectedIssuanceLabel.value = opt.label
  issuanceSearch.value = ''
  issuanceResults.value = []
}
function clearIssuance() {
  catalogForm.value.issuance_id = null
  selectedIssuanceLabel.value = ''
}

// ── Load conflict check (soft warning, never blocks save) ──────────────
const loadConflictWarning = ref('')
async function checkLoadConflict(userId) {
  if (!filters.term_id) return
  const override = catalogForm.value.member_load_overrides[userId]
  const { data } = await axios.get(route('pm-committees.load-conflict-check'), {
    params: {
      user_id: userId,
      term_id: filters.term_id,
      additional_units: override || 0,
      exclude_committee_id: catalogForm.value.id,
    },
  })
  loadConflictWarning.value = data.exceeds
    ? `This member's total active committee load this term would be ${data.projected_total} units — above the ${data.threshold}-unit guideline. This is a warning only; saving is still allowed.`
    : ''
}

const submitCatalogCommittee = () => {
  const payload = {
    name: catalogForm.value.name,
    head_id: catalogForm.value.head_id || null,
    description: catalogForm.value.description,
    fiscal_year: catalogForm.value.fiscal_year ? Number(catalogForm.value.fiscal_year) : null,
    max_members: catalogForm.value.max_members || null,
    scope_type: catalogForm.value.scope_type,
    school_year_id: catalogForm.value.scope_type === 'school_year' ? catalogForm.value.school_year_id : null,
    season_starts_at: catalogForm.value.scope_type === 'seasonal' ? catalogForm.value.season_starts_at : null,
    season_ends_at: catalogForm.value.scope_type === 'seasonal' ? catalogForm.value.season_ends_at : null,
    so_number: catalogForm.value.so_number || null,
    issuance_id: catalogForm.value.issuance_id,
    chairperson_load_units: catalogForm.value.chairperson_load_units || 0,
    member_load_units: catalogForm.value.member_load_units || 0,
    has_subcommittees: catalogForm.value.has_subcommittees,
    plan_ids: catalogForm.value.plan_ids,
  }

  if (catalogForm.value.has_subcommittees) {
    payload.sub_committees = catalogForm.value.sub_committees.map(sub => ({
      id: sub.id || undefined,
      name: sub.name,
      head_id: sub.head_id || null,
      member_ids: sub.member_ids,
      member_tasks: sub.member_tasks,
      member_roles: sub.member_roles,
      member_load_overrides: sub.member_load_overrides,
    }))
  } else {
    payload.member_ids = catalogForm.value.member_ids
    payload.member_tasks = catalogForm.value.member_tasks
    payload.member_roles = catalogForm.value.member_roles
    payload.member_load_overrides = catalogForm.value.member_load_overrides
  }

  if (catalogModalMode.value === "create") {
    catalogSubmit.post(route("pm-committees.catalog.store"), payload, { onSuccess: () => closeCatalogModal() })
  } else if (catalogModalMode.value === "amend") {
    catalogSubmit.post(route("pm-committees.catalog.amend", amendSourceId.value), payload, { onSuccess: () => closeCatalogModal() })
  } else {
    catalogSubmit.put(route("pm-committees.catalog.update", catalogForm.value.id), payload, { onSuccess: () => closeCatalogModal() })
  }
}

const deleteCatalogCommittee = async (committee) => {
  const ok = await confirmDelete(`Delete "${committee.name}"? This cannot be undone.`)
  if (!ok) return
  catalogSubmit.delete(route("pm-committees.catalog.destroy", committee.id))
}

// ── Revoke ───────────────────────────────────────────────────────────────
const showRevokeModal = ref(false)
const revokeTarget = ref(null)
const revokeReason = ref('')
const revokeSubmitting = ref(false)
function openRevokeModal(committee) {
  revokeTarget.value = committee
  revokeReason.value = ''
  showRevokeModal.value = true
}
function submitRevoke() {
  revokeSubmitting.value = true
  router.post(route('pm-committees.catalog.revoke', revokeTarget.value.id), { revocation_reason: revokeReason.value }, {
    onFinish: () => { revokeSubmitting.value = false; showRevokeModal.value = false },
  })
}

// ── Amend ──────────────────────────────────────────────────────────────
function openAmendModal(committee) {
  openCatalogModal('amend', committee)
}

// ── Export ───────────────────────────────────────────────────────────────
const showExportModal = ref(false)
const exportTarget = ref(null)
function openExportMenu(committee) {
  exportTarget.value = committee
  showExportModal.value = true
}

// simple click-outside directive for the row action menu
// Deferring the listener attachment with setTimeout is required: the menu
// mounts synchronously during the same click that opens it (toggleMenu),
// and that click event is still bubbling up to `document` when `mounted()`
// runs. Attaching the listener immediately would let it catch that same
// in-flight click and close the menu the instant it opens.
const vClickOutside = {
  mounted(el, binding) {
    el._clickOutside = (e) => { if (!el.contains(e.target)) binding.value(e) }
    el._clickOutsideTimer = setTimeout(() => {
      document.addEventListener('click', el._clickOutside)
    }, 0)
  },
  unmounted(el) {
    clearTimeout(el._clickOutsideTimer)
    document.removeEventListener('click', el._clickOutside)
  },
}
</script>
