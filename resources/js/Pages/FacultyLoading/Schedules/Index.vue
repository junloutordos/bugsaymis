<template>
  <Head :title="pageTitle" />
  <AdminLayout :title="pageTitle">
    <div class="space-y-5">

      <AppPageHeader :title="pageTitle" :subtitle="pageSubtitle">
        <template #actions>
          <template v-if="isManage">
            <!-- Secondary tools live in one dropdown so the header never overflows -->
            <Dropdown v-if="!isMyPage" align="right" width="56">
              <template #trigger>
                <AppButton variant="secondary">
                  <WrenchScrewdriverIcon class="h-4 w-4" /> Tools
                  <span v-if="openSwapRequests.length" class="ml-1 rounded-full bg-amber-100 px-1.5 text-xs text-amber-800">{{ openSwapRequests.length }}</span>
                  <ChevronDownIcon class="h-3.5 w-3.5" />
                </AppButton>
              </template>
              <template #content>
                <button type="button" @click="swapReviewModal = true" :class="toolItemClass">
                  <ArrowsRightLeftIcon class="h-4 w-4 text-slate-400" /> Swap Requests
                  <span v-if="openSwapRequests.length" class="ml-auto rounded-full bg-amber-100 px-1.5 text-xs text-amber-800">{{ openSwapRequests.length }}</span>
                </button>
                <button v-if="viewBy === 'section' || viewBy === 'faculty'" type="button"
                  :disabled="!schedules.length" @click="printAll" :class="toolItemClass">
                  <PrinterIcon class="h-4 w-4 text-slate-400" /> Print All
                </button>
                <Link :href="route('faculty-loading.schedules.day-adjustments.index', { term_id: filters.term_id })" :class="toolItemClass">
                  <CalendarDaysIcon class="h-4 w-4 text-slate-400" /> Adjusted Day Schedules
                </Link>
                <Link v-if="!scheduleLocked" :href="route('faculty-loading.auto-schedule.index')" :class="toolItemClass">
                  <SparklesIcon class="h-4 w-4 text-slate-400" /> AI Generate
                </Link>
                <button type="button"
                  :disabled="scheduleLocked || !unplacedLoads.length || autoPlace.loading"
                  @click="runAutoPlacePreview" :class="toolItemClass">
                  <BoltIcon class="h-4 w-4 text-slate-400" /> Auto-Place Remaining
                </button>
              </template>
            </Dropdown>
            <AppButton v-if="isMyPage && !scheduleLocked" variant="secondary" as="link" :href="route('faculty-loading.auto-schedule.index')">
              <SparklesIcon class="h-4 w-4" /> AI Generate
            </AppButton>
            <AppButton :disabled="scheduleLocked" @click="openForm()">
              <PlusIcon class="h-4 w-4" /> Assign Schedule
            </AppButton>
            <AppButton v-if="!isMyPage" variant="secondary" :disabled="scheduleLocked" @click="openScheduleLockManager()">
              <LockClosedIcon class="h-4 w-4" /> Section Locks
            </AppButton>
            <AppButton v-if="canSubmitSchedule && !scheduleLocked" :disabled="!schedules.length || scheduleScopeLocks.length"
              :title="scheduleScopeLocks.length ? 'Release all section locks before submitting to OCD' : ''" @click="submitSchedule">
              <PaperAirplaneIcon class="h-4 w-4" /> Submit to OCD
            </AppButton>
          </template>
          <!-- My Faculty Schedule is pinned to self-mode (isManage is always false here),
               so this is the only entry point faculty have into the adjusted-day schedule. -->
          <AppButton v-if="isMyPage" variant="secondary" as="link" :href="route('faculty-loading.schedules.day-adjustments.index')">
            <CalendarDaysIcon class="h-4 w-4" /> Adjusted Day Schedules
          </AppButton>
          <!-- Unit heads (AUH) plot/adjust classes for their own faculty. -->
          <AppButton v-if="isUnit && !isMyPage" :disabled="scheduleLocked" @click="openForm()">
            <PlusIcon class="h-4 w-4" /> Assign Schedule
          </AppButton>
          <AppButton v-if="(!isManage || isMyPage) && canRequestSwap" variant="secondary" :disabled="!requestableSchedules.length" @click="openSwapRequest">
            <ArrowsRightLeftIcon class="h-4 w-4" /> Request Swap
          </AppButton>
          <AppButton v-if="canConforme" variant="primary" @click="signConforme">
            <PencilSquareIcon class="h-4 w-4" /> Sign Conforme
          </AppButton>
          <AppButton v-if="isManage || isReview" variant="secondary" @click="openVersions">
            <ArchiveBoxIcon class="h-4 w-4" /> Versions
          </AppButton>
          <AppButton v-if="isManage || isUnit" variant="secondary" :disabled="!recentlyRemoved.length" @click="removedModal = true">
            <TrashIcon class="h-4 w-4" /> Removed
            <span v-if="recentlyRemoved.length" class="ml-1 rounded-full bg-rose-100 px-1.5 text-xs text-rose-700">{{ recentlyRemoved.length }}</span>
          </AppButton>
          <AppButton v-if="(isManage || isUnit) && !isReview" variant="secondary" :disabled="!moveHistory.length || dragBusy"
            :title="moveHistory.length ? `Undo last move (${moveHistory.length} available)` : 'No moves to undo'"
            @click="undoLastMove">
            <ArrowUturnLeftIcon class="h-4 w-4" /> Undo
            <span v-if="moveHistory.length > 1" class="ml-1 rounded-full bg-indigo-100 px-1.5 text-xs text-indigo-700">{{ moveHistory.length }}</span>
          </AppButton>
          <AppButton v-if="!isReview && !isAdvisory" :variant="isManage ? 'secondary' : 'primary'" :disabled="scheduleLocked" @click="openNonTeachingForm()">
            <ClockIcon class="h-4 w-4" /> Add Non-teaching
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Flash -->
      <div v-if="$page.props.flash?.success"
        class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>
      <div v-if="Object.keys($page.props.errors ?? {}).length"
        class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-4 py-3 text-sm space-y-1">
        <p v-for="(msg, key) in $page.props.errors" :key="key">{{ msg }}</p>
      </div>

      <div v-if="approvalBatch" class="flex flex-wrap items-center justify-between gap-3 border px-4 py-3 text-sm"
        :class="approvalStatusClass">
        <div>
          <span class="font-semibold">Schedule approval:</span>
          {{ approvalStatusLabel }}
          <span v-if="approvalBatch.return_remarks"> — {{ approvalBatch.return_remarks }}</span>
        </div>
        <span v-if="approvalBatch.conforme_signed" class="font-medium">Conforme signed</span>
      </div>

      <!-- Official time + lunch — self view only, mirrors the print sheet and
           comes from the faculty member's HR-approved work schedule. -->
      <div v-if="isSelf && myOfficialTimeRows.length" class="rounded-lg border border-indigo-100 bg-indigo-50/60 px-4 py-3 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
          <span class="font-semibold text-indigo-700">My Official Time &amp; Lunch</span>
          <span class="text-xs text-indigo-500">From your HR-approved work schedule — to change it, submit a new schedule under My Work Schedule</span>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
          <div v-for="row in myOfficialTimeRows" :key="row.day" class="rounded-md bg-white/70 px-3 py-2">
            <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">{{ row.day.slice(0, 3) }}</p>
            <p class="text-xs text-slate-700 font-mono mt-0.5">{{ row.official }}</p>
            <p class="text-xs text-slate-400 font-mono mt-0.5">Lunch: {{ row.lunch }}</p>
          </div>
        </div>
      </div>

      <!-- Filters -->
      <AppFilterBar>
        <div v-if="!isSelf && !isAdvisory" class="inline-flex rounded-lg border border-slate-200 overflow-hidden text-sm shrink-0">
          <button type="button" @click="setViewBy('section')"
            :class="['px-3 py-1.5 font-medium transition-colors', viewBy === 'section' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
            By Section
          </button>
          <button type="button" @click="setViewBy('faculty')"
            :class="['px-3 py-1.5 font-medium border-l border-slate-200 transition-colors', viewBy === 'faculty' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
            By Faculty
          </button>
          <button type="button" @click="setViewBy('grade')"
            :class="['px-3 py-1.5 font-medium border-l border-slate-200 transition-colors', viewBy === 'grade' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
            By Year Level
          </button>
          <button type="button" @click="setViewBy('subject')"
            :class="['px-3 py-1.5 font-medium border-l border-slate-200 transition-colors', viewBy === 'subject' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
            By Subject
          </button>
        </div>
        <select v-model="filters.term_id" @change="applyFilters"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option v-for="t in terms" :key="t.id" :value="t.id">
            {{ t.label }}{{ t.is_current ? ' (current)' : '' }}
          </option>
        </select>
        <select v-if="!isSelf && viewBy === 'section'" v-model="filters.section_id" @change="applyFilters"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option :value="null">All Sections</option>
          <option v-for="sec in sections" :key="sec.id" :value="sec.id">
            Grade {{ sec.levelid }} — {{ sec.sectionname }}
          </option>
        </select>
        <select v-else-if="!isSelf && viewBy === 'faculty'" v-model="filters.faculty_id" @change="applyFilters"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option :value="null">All Faculty</option>
          <option v-for="f in faculty" :key="f.id" :value="f.id">{{ f.name }}</option>
        </select>
        <select v-else-if="!isSelf && viewBy === 'grade'" v-model="gradeFilter"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option :value="null">All Grades</option>
          <option v-for="g in GRADE_LEVELS" :key="g" :value="g">Grade {{ g }}</option>
        </select>
        <select v-else-if="!isSelf && viewBy === 'subject'" v-model="subjectFilter"
          class="text-sm border border-slate-200 rounded-lg px-3 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option :value="null">All Subjects</option>
          <option v-for="s in subjects" :key="s.id" :value="s.id">{{ s.code }} — {{ s.name }}</option>
        </select>
      </AppFilterBar>

      <div class="space-y-6">

          <!-- Empty state -->
          <AppCard v-if="groupsWithSchedules.length === 0">
            <EmptyState title="No schedules found"
              :subtitle="isManage ? 'Assign a schedule or use AI Generate to get started.' : 'No schedule entries for this term yet. Use Add Non-teaching to block time on your calendar.'"
              :icon="CalendarIcon" />
          </AppCard>

          <!-- Calendar cards per section / per faculty -->
          <template v-else>
            <template v-for="groupId in groupsWithSchedules" :key="groupId">

              <!-- Division/Office divider (By Faculty view only) -->
              <div v-if="shouldShowUnitHeader(groupId)"
                class="pt-2 first:pt-0 px-1 text-xs font-semibold text-slate-500 uppercase tracking-wide">
                {{ facultyUnitLabel(groupId) }}
              </div>

              <!-- Science Core divider (By Section view) — separates G11/G12
                   leveled-science offerings from the homeroom sections above -->
              <div v-if="shouldShowScienceCoreHeader(groupId)"
                class="mt-3 flex items-center gap-2 border-t border-violet-200 pt-3 px-1">
                <span class="inline-flex items-center gap-1.5 rounded-full bg-violet-50 px-2.5 py-0.5 text-xs font-semibold uppercase tracking-wide text-violet-700 ring-1 ring-violet-100">
                  Science Core
                </span>
                <span class="text-xs text-slate-400">Grade-wide offerings — students attend whichever matches their track</span>
              </div>

              <!-- Electives divider (By Section view) — separates cross-section
                   elective offerings from the sections above -->
              <div v-if="shouldShowElectiveHeader(groupId)"
                class="mt-3 flex items-center gap-2 border-t border-amber-200 pt-3 px-1">
                <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold uppercase tracking-wide text-amber-700 ring-1 ring-amber-100">
                  Electives
                </span>
                <span class="text-xs text-slate-400">Cross-section offerings — students attend during the elective window</span>
              </div>

              <ScheduleCalendarCard
                :title="cardTitle(groupId)"
                :subtitle="sectionAdviserName(groupId)"
                :title-badge="viewBy === 'section' ? ('Grade ' + groupHeaderInfo(groupId).grade_level) : null"
                :meta="'· ' + (byGroup[groupId]?.length ?? 0) + ' slot(s)'"
                :events-by-day="cardEventsByDay(groupId)"
                :day-configs="dayConfigsForGroup(groupId)"
                :editable="!isReadOnly && !isOverviewMode && !scheduleLocked && !cardIsScopeLocked(groupId)"
                :pack-lanes="isOverviewMode"
                :legend="subjectsInGroup(groupId)"
                :drop-preview="dropTarget?.groupId === groupId ? dropTarget : null"
                :create-draft="createDraft?.groupId === groupId ? createDraft : null"
                :dim-event-id="dragPayload?.kind === 'move' && groupKeyOf(dragPayload.schedule) === groupId ? dragPayload.schedule.id : null"
                :can-quick-create="canQuickCreate(groupId) && !cardIsScopeLocked(groupId)"
                :is-draggable="canDrag"
                :print-url="printUrlForGroup(groupId)"
                :blocked-editable="canEditBlockedFor(groupId) && !cardIsScopeLocked(groupId)"
                :blocked-drag-preview="blockedDrag && blockedDrag.groupId === groupId ? blockedDragPreview : null"
                @column-mousedown="(day, e) => onColumnMouseDown(e, groupId, day)"
                @column-dragover="(day, e) => onDragOverColumn(e, groupId, day)"
                @column-drop="(day, e) => onDropColumn(e, groupId, day)"
                @event-dragstart="(s, e) => onDragStartEvent(e, s)"
                @event-dragend="onDragEnd"
                @event-click="onEventClick"
                @event-remove="onEventRemove"
                @blocked-mousedown="(day, band, edge, e) => onBlockedMouseDown(e, groupId, day, band, edge)"
                @blocked-click="(day, band, e) => onBlockedClick(e, groupId, day, band)"
                @add-white-space="(day, e) => openWhiteSpacePopover(e, groupId, null, day)"
                @edit-consultation="(day, e) => openConsultationPopover(e, groupId, day)"
                @add-wellness="(day, e) => openWellnessPopover(e, groupId, null, day)">

                <template #header-actions>
                  <AppButton v-if="isManage && viewBy === 'section' && !scheduleLocked"
                    variant="secondary" size="sm"
                    :disabled="scopeLockForSection(groupId) && !canUnlockScope(scopeLockForSection(groupId))"
                    :title="scopeLockButtonTitle(groupId)"
                    @click="toggleSectionScopeLock(groupId)">
                    <LockClosedIcon class="h-3 w-3" /> {{ scopeLockForSection(groupId) ? 'Locked' : 'Lock' }}
                  </AppButton>
                  <AppButton v-if="isManage && viewBy === 'section' && !scheduleLocked" variant="secondary" size="sm"
                    :disabled="cardIsScopeLocked(groupId)" @click="openForm({ section_id: groupId })">
                    <PlusIcon class="h-3 w-3" /> Add
                  </AppButton>
                </template>

                <template #header-extra>
                  <div v-if="scopeLockForSection(groupId)"
                    class="flex items-center gap-2 border-b border-amber-100 bg-amber-50 px-4 py-2 text-xs text-amber-800">
                    <LockClosedIcon class="h-3.5 w-3.5 shrink-0" />
                    <span class="font-semibold">Locked {{ scopeLockScopeLabel(scopeLockForSection(groupId)) }}</span>
                    <span>by {{ scopeLockForSection(groupId).locked_by_name }}</span>
                    <span class="text-amber-600">· {{ formatScopeLockTime(scopeLockForSection(groupId).locked_at) }}</span>
                  </div>
                  <!-- Unplaced subjects for this group -->
                  <div v-if="unplacedByGroup[groupId]?.length"
                    class="px-4 py-2 bg-amber-50/70 border-b border-amber-100">
                    <div class="flex items-center justify-between gap-2">
                      <p class="text-[11px] font-semibold text-amber-700 uppercase tracking-wider">
                        Unplaced ({{ unplacedByGroup[groupId].length }}){{ !isOverviewMode ? ' — drag onto a slot below' : '' }}
                      </p>
                      <button v-if="unplacedByGroup[groupId].length > 4" type="button" @click="toggleUnplacedExpanded(groupId)"
                        class="text-[11px] font-medium text-amber-600 hover:text-amber-800 shrink-0">
                        {{ isUnplacedExpanded(groupId) ? 'Show less' : 'Show all' }}
                      </button>
                    </div>
                    <div class="flex flex-wrap gap-1.5 mt-1.5">
                      <div v-for="load in visibleUnplaced(groupId)" :key="load.load_assignment_id"
                        :draggable="!scheduleLocked && !isOverviewMode && !load.is_locked && !isSectionScopeLocked(load.section_id)"
                        @dragstart="onDragStartLoad($event, load)"
                        @dragend="onDragEnd"
                        @click="openChipSuggestions($event, load)"
                        :title="!isOverviewMode && isManage ? 'Click for suggested slots' : null"
                        :class="['inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border text-xs font-medium select-none',
                          isOverviewMode
                            ? 'bg-amber-50 border-amber-200 text-amber-800'
                            : (load.is_locked
                                ? 'opacity-50 cursor-not-allowed bg-slate-50 border-slate-200 text-slate-400'
                                : 'bg-amber-50 border-amber-200 text-amber-800 hover:bg-amber-100 cursor-grab active:cursor-grabbing')]">
                        <LockClosedIcon v-if="!isOverviewMode && load.is_locked" class="h-3 w-3" />
                        <span class="font-bold">{{ load.subject?.code }}</span>
                        <span v-if="viewBy !== 'faculty'">· {{ load.faculty?.name ?? 'TBA' }}</span>
                        <span v-if="viewBy !== 'section'">· {{ unplacedGradeSectionLabel(load) }}</span>
                        <span class="bg-amber-200/60 px-1.5 py-0.5 rounded-full">needs {{ load.still_needed }}</span>
                      </div>
                    </div>
                  </div>
                </template>

              </ScheduleCalendarCard>

            </template>
          </template>

      </div>

    </div>

    <AppModal :show="swapRequestModal" title="Request Schedule Swap" size="md" @close="swapRequestModal = false">
      <div class="space-y-4">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Class *</label>
          <select v-model="swapRequestForm.source_schedule_id"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option :value="null">Select class...</option>
            <option v-for="s in requestableSchedules" :key="s.id" :value="s.id">
              {{ s.subject?.code }} · {{ s.day_of_week }} {{ fmtTime(s.start_time) }}–{{ fmtTime(s.end_time) }} · {{ s.section_name }}
            </option>
          </select>
        </div>
        <AppTextarea v-model="swapRequestForm.reason" label="Reason" :rows="3" required />
        <div class="grid grid-cols-3 gap-3">
          <AppSelect v-model="swapRequestForm.preferred_day" label="Preferred Day">
            <option v-for="d in WEEKDAYS" :key="d" :value="d">{{ d }}</option>
          </AppSelect>
          <AppInput v-model="swapRequestForm.preferred_start_time" type="time" label="Earliest Time" />
          <AppInput v-model="swapRequestForm.preferred_end_time" type="time" label="Latest Time" />
        </div>
        <div v-if="openSwapRequests.length" class="border-t border-slate-200 pt-3">
          <p class="mb-2 text-xs font-semibold uppercase text-slate-500">Open requests</p>
          <div v-for="request in openSwapRequests" :key="request.id" class="flex items-center justify-between gap-3 py-1.5 text-sm">
            <span class="text-slate-700">{{ request.source?.subject }} · {{ request.source?.day }} {{ request.source?.start }}</span>
            <AppButton v-if="request.status === 'pending'" variant="ghost" size="sm" @click="cancelSwapRequest(request)">Cancel</AppButton>
            <span v-else class="text-xs text-amber-700">{{ swapStatusLabel(request.status) }}</span>
          </div>
        </div>
      </div>
      <template #footer>
        <AppButton variant="ghost" @click="swapRequestModal = false">Cancel</AppButton>
        <AppButton :loading="swapRequestForm.processing" @click="submitSwapRequest">
          <PaperAirplaneIcon class="h-4 w-4" /> Submit Request
        </AppButton>
      </template>
    </AppModal>

    <AppModal :show="swapReviewModal" title="Schedule Swap Requests" size="xl" @close="closeSwapReview">
      <div v-if="!swapRequests.length" class="py-10 text-center text-sm text-slate-500">No swap requests for this term.</div>
      <div v-else class="grid gap-5 lg:grid-cols-[300px_minmax(0,1fr)]">
        <div class="max-h-[560px] overflow-y-auto border-r border-slate-200 pr-3 space-y-2">
          <button v-for="request in swapRequests" :key="request.id" type="button" @click="selectSwapRequest(request)"
            :class="['w-full border p-3 text-left transition-colors', selectedSwapRequest?.id === request.id ? 'border-indigo-500 bg-indigo-50' : 'border-slate-200 hover:bg-slate-50']">
            <div class="flex items-start justify-between gap-2">
              <span class="text-sm font-semibold text-slate-800">{{ request.source?.subject ?? 'Removed class' }}</span>
              <span :class="swapStatusClass(request.status)" class="text-[11px] font-medium uppercase">{{ swapStatusLabel(request.status) }}</span>
            </div>
            <p class="mt-1 text-xs text-slate-600">{{ request.requester }} · G{{ request.source?.grade }} {{ request.source?.section }}</p>
            <p class="mt-1 text-xs text-slate-500">{{ request.source?.day }} {{ request.source?.start }}–{{ request.source?.end }}</p>
          </button>
        </div>

        <div v-if="selectedSwapRequest" class="min-w-0 space-y-4">
          <div class="border-b border-slate-200 pb-3">
            <p class="text-sm font-semibold text-slate-800">{{ selectedSwapRequest.requester }} requested a change</p>
            <p class="mt-1 text-sm text-slate-600">{{ selectedSwapRequest.reason }}</p>
          </div>
          <div v-if="swapCandidatesLoading" class="py-10 text-center text-sm text-slate-500">Checking all valid slots and swap partners...</div>
          <div v-else-if="swapCandidates.length" class="max-h-[420px] space-y-2 overflow-y-auto pr-1">
            <div v-for="candidate in swapCandidates" :key="candidate.id" class="border border-slate-200 p-3">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <p class="text-sm font-semibold text-slate-800">{{ candidate.label }}</p>
                  <p class="mt-1 text-xs text-slate-600">
                    Requested class → {{ candidate.source_new.day_of_week }} {{ candidate.source_new.start_time }}–{{ candidate.source_new.end_time }}
                  </p>
                  <p v-if="candidate.target" class="mt-0.5 text-xs text-slate-600">
                    {{ candidate.target.subject }} → {{ candidate.target_new.day_of_week }} {{ candidate.target_new.start_time }}–{{ candidate.target_new.end_time }}
                  </p>
                  <p v-if="candidate.type === 'swap_with_rooms'" class="mt-1 text-xs font-medium text-amber-700">Classrooms are exchanged with the time slots.</p>
                  <p v-for="warning in candidate.warnings" :key="warning" class="mt-1 text-xs text-amber-700">{{ warning }}</p>
                </div>
                <AppButton size="sm" @click="applySwapCandidate(candidate)">Select</AppButton>
              </div>
            </div>
          </div>
          <div v-else-if="swapCandidatesLoaded" class="py-10 text-center text-sm text-slate-500">
            No valid exact swap or vacant slot satisfies all scheduling rules.
          </div>
          <div v-else class="py-10 text-center">
            <AppButton :disabled="!['pending', 'recommended'].includes(selectedSwapRequest.status)" @click="findSwapCandidates">
              <MagnifyingGlassIcon class="h-4 w-4" /> Find Possible Swaps
            </AppButton>
          </div>
        </div>
      </div>
      <template #footer>
        <AppButton v-if="selectedSwapRequest && ['pending', 'recommended'].includes(selectedSwapRequest.status)" variant="danger" @click="declineSwapRequest">Decline</AppButton>
        <AppButton variant="ghost" @click="closeSwapReview">Close</AppButton>
      </template>
    </AppModal>

    <!-- Schedule Versions: save/compare/restore checkpoints of the current tentative schedule -->
    <AppModal :show="versionsModal" title="Schedule Versions" size="xl" @close="closeVersions">
      <div class="grid gap-5 lg:grid-cols-[320px_minmax(0,1fr)]">
        <div class="max-h-[560px] space-y-2 overflow-y-auto border-r border-slate-200 pr-3">
          <AppButton v-if="isManage" size="sm" class="w-full justify-center" @click="saveVersionModal = true">
            <ArchiveBoxIcon class="h-4 w-4" /> Save Current as Version
          </AppButton>

          <div v-if="versionsLoading" class="py-10 text-center text-sm text-slate-500">Loading versions...</div>
          <div v-else-if="!versions.length" class="py-10 text-center text-sm text-slate-500">No saved versions for this term yet.</div>

          <div v-for="v in versions" :key="v.id"
            class="w-full border p-3 text-left transition-colors"
            :class="selectedVersionIds.includes(v.id) ? 'border-indigo-500 bg-indigo-50' : 'border-slate-200'">
            <button type="button" class="w-full text-left" @click="toggleVersionSelect(v.id)">
              <div class="flex items-start justify-between gap-2">
                <span class="text-sm font-semibold text-slate-800">{{ v.label }}</span>
                <span v-if="v.restored_at" class="text-[11px] font-medium uppercase text-indigo-600">Restored</span>
              </div>
              <p v-if="v.notes" class="mt-1 text-xs text-slate-600">{{ v.notes }}</p>
              <p class="mt-1 text-xs text-slate-500">{{ v.session_count }} session(s) · {{ v.created_by_name }}</p>
            </button>
            <div class="mt-2 flex items-center gap-2">
              <AppButton size="sm" variant="secondary" @click="compareVersion(v)">
                <ScaleIcon class="h-4 w-4" /> Compare vs Current
              </AppButton>
              <AppButton v-if="isManage" size="sm" variant="secondary" @click="restoreVersion(v)">
                <ArrowUturnLeftIcon class="h-4 w-4" /> Restore
              </AppButton>
              <AppButton v-if="isManage" size="sm" variant="danger" @click="deleteVersion(v)">
                <TrashIcon class="h-4 w-4" />
              </AppButton>
            </div>
          </div>

          <AppButton v-if="selectedVersionIds.length === 2" class="w-full justify-center" @click="compareSelected">
            <ScaleIcon class="h-4 w-4" /> Compare Selected
          </AppButton>
        </div>

        <div class="min-w-0">
          <div v-if="compareLoading" class="py-10 text-center text-sm text-slate-500">Comparing...</div>
          <div v-else-if="!compareResult" class="py-10 text-center text-sm text-slate-500">
            Select a version's "Compare vs Current," or select two versions and "Compare Selected."
          </div>
          <div v-else class="space-y-4">
            <div class="grid grid-cols-2 gap-3 text-sm">
              <div class="border border-slate-200 p-3">
                <p class="text-xs font-semibold uppercase text-slate-500">{{ compareLabelA }}</p>
                <p class="mt-1 text-slate-800">{{ compareResult.summary.a.total_sessions }} sessions · {{ compareResult.summary.a.sections_used }} sections</p>
              </div>
              <div class="border border-slate-200 p-3">
                <p class="text-xs font-semibold uppercase text-slate-500">{{ compareLabelB }}</p>
                <p class="mt-1 text-slate-800">{{ compareResult.summary.b.total_sessions }} sessions · {{ compareResult.summary.b.sections_used }} sections</p>
              </div>
            </div>

            <div v-if="!compareResult.diff.length" class="py-6 text-center text-sm text-slate-500">
              No differences — every teaching assignment lands on the same day/time in both.
            </div>
            <div v-else class="max-h-[420px] space-y-2 overflow-y-auto pr-1">
              <div v-for="entry in compareResult.diff" :key="entry.load_assignment_id" class="border border-slate-200 p-3">
                <p class="text-sm font-semibold text-slate-800">{{ entry.label }}</p>
                <p v-for="slot in entry.removed" :key="'r-'+slot" class="mt-1 text-xs text-rose-700">− {{ slot }}</p>
                <p v-for="slot in entry.added" :key="'a-'+slot" class="mt-1 text-xs text-emerald-700">+ {{ slot }}</p>
              </div>
            </div>
          </div>
        </div>
      </div>
      <template #footer>
        <AppButton variant="ghost" @click="closeVersions">Close</AppButton>
      </template>
    </AppModal>

    <AppModal :show="saveVersionModal" title="Save Current Schedule as Version" size="sm" @close="saveVersionModal = false">
      <div class="space-y-4">
        <AppInput v-model="versionForm.label" label="Label" required maxlength="100" placeholder="e.g. AI draft — before manual tweaks" />
        <AppTextarea v-model="versionForm.notes" label="Notes (optional)" :rows="3" />
      </div>
      <template #footer>
        <AppButton variant="ghost" @click="saveVersionModal = false">Cancel</AppButton>
        <AppButton :loading="versionForm.processing" @click="submitVersion">
          <ArchiveBoxIcon class="h-4 w-4" /> Save Version
        </AppButton>
      </template>
    </AppModal>

    <!-- Recently Removed: recovery for a wrongfully dropped schedule. A row that
         was removed with the "x" on the calendar sits here as cancelled until
         it's restored or permanently deleted. -->
    <AppModal :show="removedModal" title="Recently Removed" size="lg" @close="removedModal = false">
      <div v-if="!recentlyRemoved.length" class="py-10 text-center text-sm text-slate-500">
        Nothing removed for this view.
      </div>
      <div v-else class="max-h-[480px] space-y-2 overflow-y-auto pr-1">
        <div v-for="s in recentlyRemoved" :key="s.id" class="flex items-start justify-between gap-3 border border-slate-200 p-3">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-slate-800 truncate">{{ s.subject?.name ?? s.subject?.code ?? 'Class' }}</p>
            <p class="mt-0.5 text-xs text-slate-600">{{ s.section_name }}{{ s.grade_level ? ' · G' + s.grade_level : '' }} · {{ s.faculty?.name ?? 'TBA' }}</p>
            <p class="mt-0.5 text-xs text-slate-500">{{ s.day_of_week }} {{ fmtTime(s.start_time) }}–{{ fmtTime(s.end_time) }}</p>
          </div>
          <div class="flex shrink-0 items-center gap-2">
            <AppButton size="sm" variant="secondary" @click="restoreSchedule(s)">
              <ArrowUturnLeftIcon class="h-4 w-4" /> Restore
            </AppButton>
            <AppButton size="sm" variant="danger" @click="deleteScheduleForever(s)">
              <TrashIcon class="h-4 w-4" />
            </AppButton>
          </div>
        </div>
      </div>
      <template #footer>
        <AppButton variant="ghost" @click="removedModal = false">Close</AppButton>
      </template>
    </AppModal>

    <!-- Quick-create popover (Google Calendar-style) -->
    <div v-if="quickCreate" ref="qcEl"
      class="fixed z-50 w-[344px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: quickCreate.x + 'px', top: quickCreate.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          {{ quickCreate.day }} · {{ fmtTime(qc.start_time) }} – {{ fmtTime(qc.end_time) }}
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeQuickCreate">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <!-- Entry-type toggle (manage only — faculty always add blocks) -->
      <div v-if="quickCreate.allowClass" class="px-4 pb-2.5">
        <div class="inline-flex rounded-lg border border-slate-200 overflow-hidden text-xs">
          <button type="button" @click="setQcMode('class')"
            :class="['px-3 py-1.5 font-medium transition-colors', qc.mode === 'class' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
            Class
          </button>
          <button type="button" @click="setQcMode('block')"
            :class="['px-3 py-1.5 font-medium border-l border-slate-200 transition-colors', qc.mode === 'block' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']">
            {{ qcBlockLabel }}
          </button>
        </div>
      </div>

      <div class="px-4 space-y-2.5">

        <!-- Pinned context line -->
        <p v-if="quickCreate.sectionPinned" class="text-xs text-slate-500">
          Section: <span class="font-medium text-slate-700">{{ sectionLabel(quickCreate.sectionPinned) }}</span>
        </p>

        <!-- Block (non-teaching / section activity) fields -->
        <template v-if="qc.mode === 'block'">
          <input v-model="qc.title" type="text" maxlength="120"
            :placeholder="viewBy === 'section' ? 'Title — e.g. Quarterly Exam, Assembly' : 'Title — e.g. Consultation Hours'"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent" />
          <select v-model="qc.category" @change="runQuickValidate"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option value="">Category…</option>
            <option v-for="c in NON_TEACHING_CATEGORIES" :key="c.value" :value="c.value">{{ c.label }}</option>
          </select>
          <select v-if="isManage && viewBy === 'section'" v-model="qc.faculty_id" @change="runQuickValidate"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Section-wide (no faculty)</option>
            <option v-for="f in faculty" :key="f.id" :value="f.id">{{ f.name }}</option>
          </select>
        </template>

        <!-- Class fields -->
        <template v-else>
          <select v-if="!quickCreate.sectionPinned" v-model="qc.section_id" @change="runQuickValidate"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Section…</option>
            <option v-for="sec in sections" :key="sec.id" :value="sec.id">Grade {{ sec.levelid }} — {{ sec.sectionname }}</option>
          </select>
          <select v-model="qc.subject_id" @change="runQuickValidate"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Subject…</option>
            <option v-for="s in subjects" :key="s.id" :value="s.id">{{ s.code }} — {{ s.name }}</option>
          </select>
          <select v-model="qc.faculty_id" @change="runQuickValidate"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Faculty…</option>
            <option v-for="f in faculty" :key="f.id" :value="f.id">{{ f.name }}</option>
          </select>
          <select v-model="qc.classroom_id" @change="runQuickValidate"
            class="w-full text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Classroom…</option>
            <option v-for="c in classrooms" :key="c.id" :value="c.id">{{ c.name }} ({{ c.code }})</option>
          </select>
        </template>

        <!-- Time range -->
        <div class="flex items-center gap-2">
          <input v-model="qc.start_time" type="time"
            class="flex-1 text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent" />
          <span class="text-slate-400 text-sm">–</span>
          <input v-model="qc.end_time" type="time"
            class="flex-1 text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-indigo-500 focus:border-transparent" />
        </div>

        <!-- Live conflict feedback -->
        <div v-if="qcValidation?.errors?.length || qcValidation?.warnings?.length" class="space-y-1">
          <p v-for="err in qcValidation.errors ?? []" :key="err"
            class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-2.5 py-1.5 text-xs flex items-start gap-1.5">
            <ExclamationCircleIcon class="h-3.5 w-3.5 shrink-0 mt-px" /> {{ err }}
          </p>
          <p v-for="w in qcValidation.warnings ?? []" :key="w"
            class="bg-warning-50 border border-warning-100 text-warning-700 rounded-lg px-2.5 py-1.5 text-xs flex items-start gap-1.5">
            <ExclamationTriangleIcon class="h-3.5 w-3.5 shrink-0 mt-px" /> {{ w }}
          </p>
        </div>
      </div>

      <div class="flex items-center justify-between px-4 py-3">
        <button type="button" class="text-sm text-indigo-600 hover:underline font-medium" @click="qcMoreOptions">
          More options
        </button>
        <AppButton size="sm" :loading="qc.saving" :disabled="!qcCanSave" @click="saveQuickCreate">Save</AppButton>
      </div>
    </div>

    <!-- Activity/ALP band editor — composite bell-schedule setting, so it gets
         explicit fields instead of an ambiguous single drag. -->
    <div v-if="activityPopover" ref="activityEl"
      class="fixed z-50 w-[300px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: activityPopover.x + 'px', top: activityPopover.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          Grade {{ activityPopover.grade }} — {{ activityPopover.day }} Activity/ALP
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeActivityPopover">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="px-4 pb-3 space-y-3">
        <p class="text-xs text-slate-500">
          Changes apply to every Grade {{ activityPopover.grade }} section — future generations only.
        </p>

        <div v-if="!activityPopover.fullWed">
          <label class="block text-xs font-medium text-slate-600 mb-1">No more regular classes after</label>
          <input v-model="activityPopover.cutoff" type="time"
            class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Activity Proper / ALP block</label>
          <div class="flex items-center gap-2">
            <input v-model="activityPopover.alpStart" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
            <span class="text-slate-400 text-xs">to</span>
            <input v-model="activityPopover.alpEnd" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
      </div>

      <div class="flex items-center justify-end px-4 py-3 border-t border-slate-100">
        <AppButton size="sm" :loading="activityPopover.saving" @click="saveActivityPopover">Save</AppButton>
      </div>
    </div>

    <!-- Lunch scope editor: section, grade level, or campus. -->
    <div v-if="sectionLunchPopover" ref="sectionLunchEl"
      class="fixed z-50 w-[300px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: sectionLunchPopover.x + 'px', top: sectionLunchPopover.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          {{ sectionLunchPopover.sectionName }} — {{ sectionLunchPopover.day }} Lunch
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeSectionLunchPopover">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="px-4 pb-3 space-y-3">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Applies to</label>
          <div class="flex flex-col gap-1.5">
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" value="section" v-model="sectionLunchPopover.scope" @change="onLunchScopeChange('section')" /> This section only</label>
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" value="grade" v-model="sectionLunchPopover.scope" @change="onLunchScopeChange('grade')" /> Every Grade {{ sectionLunchPopover.grade }} section</label>
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" value="campus" v-model="sectionLunchPopover.scope" @change="onLunchScopeChange('campus')" /> Every section, every grade</label>
          </div>
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Lunch</label>
          <div class="flex items-center gap-2">
            <input v-model="sectionLunchPopover.start" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
            <span class="text-slate-400 text-xs">to</span>
            <input v-model="sectionLunchPopover.end" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between px-4 py-3 border-t border-slate-100">
        <button v-if="sectionLunchPopover.hasOverride" type="button"
          class="text-xs font-medium text-slate-500 hover:text-rose-600"
          :disabled="sectionLunchPopover.saving"
          @click="saveSectionLunchPopover(true)">
          Clear this scope
        </button>
        <span v-else />
        <AppButton size="sm" :loading="sectionLunchPopover.saving" @click="saveSectionLunchPopover(false)">Save</AppButton>
      </div>
    </div>

    <!-- Recess scope editor: section, grade level, or campus. -->
    <div v-if="sectionRecessPopover" ref="sectionRecessEl"
      class="fixed z-50 w-[300px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: sectionRecessPopover.x + 'px', top: sectionRecessPopover.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          {{ sectionRecessPopover.sectionName }} — {{ sectionRecessPopover.day }} Recess
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeSectionRecessPopover">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="px-4 pb-3 space-y-3">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Applies to</label>
          <div class="flex flex-col gap-1.5">
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" value="section" v-model="sectionRecessPopover.scope" @change="onRecessScopeChange('section')" /> This section only</label>
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" value="grade" v-model="sectionRecessPopover.scope" @change="onRecessScopeChange('grade')" /> Every Grade {{ sectionRecessPopover.grade }} section</label>
            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="radio" value="campus" v-model="sectionRecessPopover.scope" @change="onRecessScopeChange('campus')" /> Every section, every grade</label>
          </div>
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Recess</label>
          <div class="flex items-center gap-2">
            <input v-model="sectionRecessPopover.start" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
            <span class="text-slate-400 text-xs">to</span>
            <input v-model="sectionRecessPopover.end" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between px-4 py-3 border-t border-slate-100">
        <button v-if="sectionRecessPopover.hasOverride" type="button"
          class="text-xs font-medium text-slate-500 hover:text-rose-600"
          :disabled="sectionRecessPopover.saving"
          @click="saveSectionRecessPopover(true)">
          Clear this scope
        </button>
        <span v-else />
        <AppButton size="sm" :loading="sectionRecessPopover.saving" @click="saveSectionRecessPopover(false)">Save</AppButton>
      </div>
    </div>

    <!-- White Space popover — a free/flexible block with no grade default of
         its own. Scope choice decides who it applies to: this section only,
         every section in the grade, or every section campus-wide. -->
    <div v-if="whiteSpacePopover" ref="whiteSpaceEl"
      class="fixed z-50 w-[320px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: whiteSpacePopover.x + 'px', top: whiteSpacePopover.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          White Space — {{ whiteSpacePopover.day }}
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeWhiteSpacePopover">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="px-4 pb-3 space-y-3">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Applies to</label>
          <div class="flex flex-col gap-1.5">
            <label v-if="whiteSpacePopover.isSectionView" class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="section" v-model="whiteSpacePopover.scope" @change="onWhiteSpaceScopeChange('section')" />
              This section only ({{ whiteSpacePopover.sectionName }})
            </label>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="grade" v-model="whiteSpacePopover.scope" @change="onWhiteSpaceScopeChange('grade')" />
              Every section, Grade {{ whiteSpacePopover.grade }}
            </label>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="campus" v-model="whiteSpacePopover.scope" @change="onWhiteSpaceScopeChange('campus')" />
              Every section, every grade level
            </label>
          </div>
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Time</label>
          <div class="flex items-center gap-2">
            <input v-model="whiteSpacePopover.start" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
            <span class="text-slate-400 text-xs">to</span>
            <input v-model="whiteSpacePopover.end" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between px-4 py-3 border-t border-slate-100">
        <button v-if="whiteSpaceHasCurrentOverride" type="button"
          class="text-xs font-medium text-slate-500 hover:text-rose-600"
          :disabled="whiteSpacePopover.saving"
          @click="saveWhiteSpacePopover(true)">
          Clear
        </button>
        <span v-else />
        <AppButton size="sm" :loading="whiteSpacePopover.saving" @click="saveWhiteSpacePopover(false)">Save</AppButton>
      </div>
    </div>

    <!-- Wellness popover — mirrors White Space with the same three scopes.
         Full-Wednesday grades may deliberately set a grade/section override. -->
    <div v-if="wellnessPopover" ref="wellnessEl"
      class="fixed z-50 w-[320px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: wellnessPopover.x + 'px', top: wellnessPopover.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          Wellness — {{ wellnessPopover.day }}
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeWellnessPopover">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="px-4 pb-3 space-y-3">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Applies to</label>
          <div class="flex flex-col gap-1.5">
            <label v-if="wellnessPopover.isSectionView" class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="section" v-model="wellnessPopover.scope" @change="onWellnessScopeChange('section')" />
              This section only ({{ wellnessPopover.sectionName }})
            </label>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="grade" v-model="wellnessPopover.scope" @change="onWellnessScopeChange('grade')" />
              Every section, Grade {{ wellnessPopover.grade }}
            </label>
            <label v-if="!wellnessPopover.isFullWednesday" class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="campus" v-model="wellnessPopover.scope" @change="onWellnessScopeChange('campus')" />
              Every section, every grade level
            </label>
          </div>
          <p v-if="wellnessPopover.isFullWednesday" class="mt-2 text-xs text-slate-500">
            This grade does not inherit the campus Wednesday Wellness block. Set it for this section or Grade {{ wellnessPopover.grade }}.
          </p>
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Time</label>
          <div class="flex items-center gap-2">
            <input v-model="wellnessPopover.start" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
            <span class="text-slate-400 text-xs">to</span>
            <input v-model="wellnessPopover.end" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between px-4 py-3 border-t border-slate-100">
        <button v-if="wellnessHasCurrentOverride" type="button"
          class="text-xs font-medium text-slate-500 hover:text-rose-600"
          :disabled="wellnessPopover.saving"
          @click="saveWellnessPopover(true)">
          Clear
        </button>
        <span v-else />
        <AppButton size="sm" :loading="wellnessPopover.saving" @click="saveWellnessPopover(false)">Save</AppButton>
      </div>
    </div>

    <!-- Consultation / Home Bound scope editor. Each weekday is independent. -->
    <div v-if="consultationPopover" ref="consultationEl"
      class="fixed z-50 w-[300px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: consultationPopover.x + 'px', top: consultationPopover.y + 'px' }">

      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          Consultation / Home Bound — {{ consultationPopover.day }}
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeConsultationPopover">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>

      <div class="px-4 pb-3 space-y-3">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Applies to</label>
          <div class="flex flex-col gap-1.5">
            <label v-if="consultationPopover.isSectionView" class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="section" v-model="consultationPopover.scope" @change="onConsultationScopeChange('section')" />
              This section only ({{ consultationPopover.sectionName }})
            </label>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="grade" v-model="consultationPopover.scope" @change="onConsultationScopeChange('grade')" />
              Every section, Grade {{ consultationPopover.grade }}
            </label>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input type="radio" value="campus" v-model="consultationPopover.scope" @change="onConsultationScopeChange('campus')" />
              Every section, every grade level
            </label>
          </div>
        </div>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Time</label>
          <div class="flex items-center gap-2">
            <input v-model="consultationPopover.start" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
            <span class="text-slate-400 text-xs">to</span>
            <input v-model="consultationPopover.end" type="time"
              class="w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between px-4 py-3 border-t border-slate-100">
        <button v-if="consultationHasOverride" type="button"
          class="text-xs font-medium text-slate-500 hover:text-rose-600"
          :disabled="consultationPopover.saving"
          @click="saveConsultationPopover(true)">
          Clear this scope
        </button>
        <span v-else />
        <AppButton size="sm" :loading="consultationPopover.saving" @click="saveConsultationPopover(false)">Save</AppButton>
      </div>
    </div>

    <!-- Suggested-slots popover (click an unplaced chip) -->
    <div v-if="chipSuggest" ref="chipSuggestEl"
      class="fixed z-50 w-[300px] bg-white rounded-xl shadow-2xl border border-slate-200"
      :style="{ left: chipSuggest.x + 'px', top: chipSuggest.y + 'px' }">
      <div class="flex items-center justify-between px-4 pt-3 pb-2">
        <span class="text-sm font-semibold text-slate-800">
          {{ chipSuggest.load.subject?.code }}
          <span class="font-normal text-slate-500">· {{ chipSuggest.load.section_name }}</span>
        </span>
        <button type="button" class="text-slate-400 hover:text-slate-600 p-0.5" @click="closeChipSuggestions">
          <XMarkIcon class="h-4 w-4" />
        </button>
      </div>
      <div class="px-4 pb-3 space-y-2">
        <p v-if="chipSuggest.loading" class="text-xs text-slate-400 py-2">Finding free slots…</p>
        <template v-else-if="chipSuggest.data">
          <template v-if="chipSuggest.data.slots?.length">
            <p class="text-xs text-slate-500">
              Suggested free slots — pick one to place
              <span v-if="chipSuggest.data.session_type === 'ilp'"
                class="ml-1 inline-flex text-[10px] font-bold uppercase bg-violet-100 text-violet-700 rounded px-1.5 py-0.5">ILP</span>
            </p>
            <button v-for="slot in chipSuggest.data.slots" :key="slot.day_of_week + slot.start_time" type="button"
              class="w-full text-left text-sm border border-slate-200 rounded-lg px-3 py-2 hover:bg-indigo-50 hover:border-indigo-200 transition-colors"
              @click="pickSuggestedSlot(slot)">
              <span class="font-medium text-slate-700">{{ slot.day_of_week }}</span>
              <span class="text-slate-500"> · {{ fmtTime(slot.start_time) }} – {{ fmtTime(slot.end_time) }}</span>
            </button>
          </template>
          <template v-else>
            <p class="bg-amber-50 border border-amber-100 text-amber-800 rounded-lg px-3 py-2 text-xs">
              {{ chipSuggest.data.reason ?? 'No free slot available.' }}
            </p>
            <AppButton v-if="chipSuggest.data.can_reassign" variant="secondary" size="sm" class="w-full justify-center"
              @click="openReassign(chipSuggest.load); closeChipSuggestions()">
              <ArrowsRightLeftIcon class="h-3.5 w-3.5" /> Reassign to another faculty
            </AppButton>
          </template>
        </template>
        <p v-else class="text-xs text-danger-600 py-2">Could not load suggestions — try again.</p>
      </div>
    </div>

    <!-- Auto-Place Remaining preview/confirm modal -->
    <AutoPlacePreviewModal
      :show="autoPlace.show"
      :proposals="autoPlace.proposals"
      :failures="autoPlace.failures"
      :summary="autoPlace.summary"
      :committing="autoPlace.committing"
      :commit-errors="autoPlace.commitErrors"
      @confirm="confirmAutoPlace"
      @close="autoPlace.show = false"
      @reassign="openReassign"
      @refresh="runAutoPlacePreview" />

    <!-- Reassign-to-another-faculty mini modal -->
    <AppModal :show="!!reassign" title="Reassign Load" size="sm"
      body-class="px-6 py-4 space-y-3" @close="reassign = null">
      <template v-if="reassign">
        <p class="text-sm text-slate-600">
          Move <span class="font-semibold text-slate-800">{{ reassign.label }}</span>
          from <span class="font-medium">{{ reassign.from_name }}</span> to:
        </p>
        <select v-model="reassign.to_user_id"
          class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
          <option :value="null">Select faculty…</option>
          <option v-for="f in reassignTargets" :key="f.id" :value="f.id">{{ f.name }}</option>
        </select>
        <p class="text-xs text-slate-400">
          The load and its scheduled sessions move to the selected faculty; both loads are re-synced.
        </p>
      </template>
      <template #footer>
        <AppButton variant="secondary" @click="reassign = null">Cancel</AppButton>
        <AppButton :loading="reassign?.saving" :disabled="!reassign?.to_user_id || reassign?.saving"
          @click="confirmReassign">
          Reassign
        </AppButton>
      </template>
    </AppModal>

    <AppModal :show="scheduleLockManager.show" title="Schedule Section Locks" size="lg"
      body-class="px-6 py-4 space-y-5" @close="scheduleLockManager.show = false">
      <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-3">
        <p class="text-sm font-semibold text-slate-800">Lock plotting scope</p>
        <div class="grid gap-3 sm:grid-cols-3">
          <label v-for="option in scheduleLockScopes" :key="option.value"
            class="flex cursor-pointer items-start gap-2 rounded-lg border bg-white p-3 text-sm"
            :class="scheduleLockManager.scope_type === option.value ? 'border-indigo-400 ring-1 ring-indigo-200' : 'border-slate-200'">
            <input v-model="scheduleLockManager.scope_type" type="radio" :value="option.value" class="mt-0.5 text-indigo-600" />
            <span><span class="block font-medium text-slate-800">{{ option.label }}</span><span class="text-xs text-slate-500">{{ option.help }}</span></span>
          </label>
        </div>
        <select v-if="scheduleLockManager.scope_type === 'grade'" v-model="scheduleLockManager.grade_level"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
          <option v-for="grade in GRADE_LEVELS" :key="grade" :value="grade">Grade {{ grade }}</option>
        </select>
        <select v-if="scheduleLockManager.scope_type === 'section'" v-model="scheduleLockManager.section_id"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500">
          <option :value="null">Select section…</option>
          <option v-for="section in sections" :key="section.id" :value="section.id">
            Grade {{ section.levelid }} — {{ section.sectionname }}
          </option>
        </select>
        <AppButton :loading="scheduleLockManager.saving" :disabled="!canCreateSelectedScopeLock" @click="createSelectedScopeLock">
          <LockClosedIcon class="h-4 w-4" /> Lock Scope
        </AppButton>
      </div>

      <div>
        <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Active locks</p>
        <div v-if="!scheduleScopeLocks.length" class="rounded-lg border border-dashed border-slate-200 p-4 text-center text-sm text-slate-500">
          No collaborative schedule locks for this term.
        </div>
        <div v-else class="divide-y divide-slate-100 rounded-lg border border-slate-200">
          <div v-for="lock in scheduleScopeLocks" :key="lock.id" class="flex items-center justify-between gap-3 px-4 py-3">
            <div class="min-w-0">
              <p class="text-sm font-medium text-slate-800">{{ scopeLockDescription(lock) }}</p>
              <p class="truncate text-xs text-slate-500">Locked by {{ lock.locked_by_name }} · {{ formatScopeLockTime(lock.locked_at) }}</p>
            </div>
            <AppButton variant="secondary" size="sm" :disabled="!canUnlockScope(lock) || scheduleLockManager.saving"
              :title="canUnlockScope(lock) ? 'Unlock this scope' : 'Only the lock owner or an Administrator can unlock this scope'"
              @click="unlockScheduleScope(lock)">
              Unlock
            </AppButton>
          </div>
        </div>
      </div>

      <template #footer>
        <AppButton variant="secondary" @click="scheduleLockManager.show = false">Close</AppButton>
      </template>
    </AppModal>

    <!-- Schedule Form Modal -->
    <AppModal :show="modal" :title="modalTitle" size="lg"
      body-class="px-6 py-4 space-y-4" @close="modal = false">

      <!-- Validation result banner -->
      <div v-if="validationResult" class="space-y-1.5">
        <div v-for="err in validationResult.errors ?? []" :key="err"
          class="bg-danger-50 border border-danger-100 text-danger-600 rounded-lg px-3 py-2 text-xs flex items-start gap-1.5">
          <ExclamationCircleIcon class="h-4 w-4 shrink-0 mt-0.5" /> {{ err }}
        </div>
        <div v-for="w in validationResult.warnings ?? []" :key="w"
          class="bg-warning-50 border border-warning-100 text-warning-700 rounded-lg px-3 py-2 text-xs flex items-start gap-1.5">
          <ExclamationTriangleIcon class="h-4 w-4 shrink-0 mt-0.5" />
          <span class="flex-1">{{ w }}</span>
          <button v-if="w === patternWarning && form.id" type="button" :disabled="realigning"
            class="shrink-0 font-medium underline decoration-dotted hover:text-warning-900 disabled:opacity-50"
            @click="realignToPattern">
            {{ realigning ? 'Realigning…' : 'Realign to pattern' }}
          </button>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-3">
        <template v-if="form.entry_type === 'non_teaching'">
          <div class="col-span-2">
            <AppInput v-model="form.title" label="Title" required placeholder="e.g. Consultation Hours, Research Block" />
          </div>
          <div class="col-span-2">
            <AppSelect v-model="form.category" label="Category" placeholder="Select category...">
              <option v-for="c in NON_TEACHING_CATEGORIES" :key="c.value" :value="c.value">{{ c.label }}</option>
            </AppSelect>
          </div>
        </template>
        <div class="col-span-2">
          <label class="block text-xs font-medium text-slate-600 mb-1">
            Faculty {{ form.entry_type === 'non_teaching' ? '' : '*' }}
          </label>
          <select v-model="form.faculty_id" :disabled="isSelf"
            class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-transparent disabled:bg-slate-50 disabled:text-slate-500">
            <option :value="null">{{ form.entry_type === 'non_teaching' ? 'No faculty (section-wide)' : 'Select faculty...' }}</option>
            <option v-for="f in faculty" :key="f.id" :value="f.id">{{ f.name }}</option>
          </select>
        </div>
        <div v-if="form.entry_type !== 'non_teaching'" class="col-span-2">
          <label class="block text-xs font-medium text-slate-600 mb-1">Subject *</label>
          <select v-model="form.subject_id"
            class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Select subject...</option>
            <option v-for="s in subjects" :key="s.id" :value="s.id">{{ s.code }} — {{ s.name }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">
            Section {{ form.entry_type === 'non_teaching' ? '' : '*' }}
          </label>
          <select v-model="form.section_id"
            class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">{{ form.entry_type === 'non_teaching' ? 'No section' : 'Select section...' }}</option>
            <option v-for="sec in sections" :key="sec.id" :value="sec.id">
              Grade {{ sec.levelid }} — {{ sec.sectionname }}
            </option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">
            Classroom {{ form.entry_type === 'non_teaching' ? '' : '*' }}
          </label>
          <select v-model="form.classroom_id"
            class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">{{ form.entry_type === 'non_teaching' ? 'No room' : 'Select classroom...' }}</option>
            <option v-for="c in classrooms" :key="c.id" :value="c.id">{{ c.name }} ({{ c.code }})</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Academic Term *</label>
          <select v-model="form.academic_term_id"
            class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:ring-2 focus:ring-indigo-500 focus:border-transparent">
            <option :value="null">Select term...</option>
            <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.label }}</option>
          </select>
        </div>
        <AppSelect v-model="form.day_of_week" label="Day" required placeholder="Select day...">
          <option v-for="d in WEEKDAYS" :key="d" :value="d">{{ d }}</option>
        </AppSelect>
        <AppInput v-model="form.start_time" type="time" label="Start Time" required />
        <div>
          <AppInput v-model="form.end_time" type="time" label="End Time" required :disabled="isNewPlacement" />
          <p v-if="isNewPlacement" class="mt-1 text-xs"
            :class="form.session_type === 'ilp' ? 'text-violet-600 font-medium' : 'text-slate-500'">
            {{ form.session_type === 'ilp' ? '30 min · ILP session (auto-tagged)' : '50 min · Regular session' }}
          </p>
        </div>
        <AppSelect v-model="form.status" label="Status" :show-blank="false">
          <option value="active">Active</option>
          <option value="tentative">Tentative</option>
          <option v-if="form.id && form.entry_type !== 'non_teaching'" value="cancelled">Cancelled</option>
        </AppSelect>
        <div class="col-span-2">
          <AppTextarea v-model="form.remarks" label="Remarks" :rows="2" />
        </div>

        <!-- Override warnings -->
        <div v-if="validationResult && validationResult.warnings?.length && !validationResult.errors?.length"
          class="col-span-2 flex items-center gap-2">
          <input v-model="form.force" type="checkbox" id="force-save" class="rounded text-amber-500" />
          <label for="force-save" class="text-sm text-amber-700">
            I acknowledge the warnings — save anyway
          </label>
        </div>
      </div>

      <template #footer>
        <div class="flex justify-between items-center gap-3 w-full">
          <div class="flex gap-2">
            <AppButton variant="secondary" @click="checkConflicts">
              <MagnifyingGlassIcon class="h-4 w-4" /> Check Conflicts
            </AppButton>
            <AppButton v-if="form.id && form.entry_type === 'non_teaching'" variant="danger" @click="removeNonTeaching">
              <TrashIcon class="h-4 w-4" /> Remove
            </AppButton>
            <AppButton v-if="form.id && form.status === 'cancelled' && form.entry_type !== 'non_teaching'"
              variant="danger" @click="deletePermanently">
              <TrashIcon class="h-4 w-4" /> Delete Permanently
            </AppButton>
          </div>
          <div class="flex gap-2">
            <AppButton variant="ghost" @click="modal = false">Cancel</AppButton>
            <AppButton :loading="form.processing" @click="save">{{ form.id ? 'Update' : 'Save' }}</AppButton>
          </div>
        </div>
      </template>
    </AppModal>

  </AdminLayout>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import Dropdown from '@/Components/Dropdown.vue'
import ScheduleCalendarCard from '@/Components/FacultyLoading/ScheduleCalendarCard.vue'
import AutoPlacePreviewModal from '@/Components/FacultyLoading/AutoPlacePreviewModal.vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import {
  ArchiveBoxIcon, ArrowsRightLeftIcon, ArrowUturnLeftIcon, BoltIcon, CalendarDaysIcon, CalendarIcon, CheckCircleIcon, ChevronDownIcon, ClockIcon, ExclamationCircleIcon,
  ExclamationTriangleIcon, LockClosedIcon, MagnifyingGlassIcon, PaperAirplaneIcon, PencilSquareIcon, PlusIcon, PrinterIcon, ScaleIcon, SparklesIcon, TrashIcon,
  WrenchScrewdriverIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

// ── Calendar constants ───────────────────────────────────────────────────────

const WEEKDAYS  = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday']
const CAL_START = 7 * 60   // 7:00 AM in minutes
const CAL_END   = 17 * 60  // 5:00 PM in minutes — must match ScheduleCalendarCard's canvas
const SCALE     = 1.5            // px per minute — used by the mousedown/drag-to-create math below

// ── Props ────────────────────────────────────────────────────────────────────

const props = defineProps({
  schedules:   { type: Array,  default: () => [] },
  terms:       { type: Array,  default: () => [] },
  faculty:     { type: Array,  default: () => [] },
  subjects:    { type: Array,  default: () => [] },
  classrooms:  { type: Array,  default: () => [] },
  sections:    { type: Array,  default: () => [] },
  currentTerm: { type: Object, default: null },
  filters:     { type: Object, default: () => ({}) },
  dayConfigsByGrade: { type: Object, default: () => ({}) },
  dayConfigsBySection: { type: Object, default: () => ({}) },
  unplacedLoads: { type: Array, default: () => [] },
  capability:  { type: Object, default: () => ({ level: 'manage' }) },
  pageMode:    { type: String, default: 'admin' }, // 'admin' | 'my'
  approvalBatch: { type: Object, default: null },
  canSubmitSchedule: { type: Boolean, default: false },
  swapRequests: { type: Array, default: () => [] },
  canRequestSwap: { type: Boolean, default: false },
  canEditBellSchedule: { type: Boolean, default: false },
  scheduleScopeLocks: { type: Array, default: () => [] },
  scheduleScopeLocksBySection: { type: Object, default: () => ({}) },
  scheduleLockActor: { type: Object, default: () => ({ id: null, is_admin: false }) },
  bellScheduleSettings: { type: Object, default: null },
  bellScheduleTimetables: { type: Object, default: null },
  whiteSpaceByGrade: { type: Object, default: () => ({}) },
  whiteSpaceCampus: { type: Object, default: () => ({}) },
  wellnessByGrade: { type: Object, default: () => ({}) },
  wellnessCampus: { type: Object, default: () => ({}) },
  wednesdayFullGrades: { type: Array, default: () => [] },
  consultationByGrade: { type: Object, default: () => ({}) },
  consultationCampus: { type: Object, default: () => ({}) },
  consultationBySection: { type: Object, default: () => ({}) },
  lunchByGrade: { type: Object, default: () => ({}) },
  lunchCampus: { type: Object, default: () => ({}) },
  recessByGrade: { type: Object, default: () => ({}) },
  recessCampus: { type: Object, default: () => ({}) },
  myOfficialTimes: { type: Object, default: null },
  officialTimesByFaculty: { type: Object, default: () => ({}) },
})

const scheduleBlockError = (err) => {
  const errors = err.response?.data?.errors ?? {}
  return errors.time?.[0]
    ?? Object.values(errors).flat().find(Boolean)
    ?? err.response?.data?.message
    ?? 'Please review the values.'
}

// ── Capability (manage = CID/admin, unit = AUH, self = own calendar only) ────

const isManage = computed(() => props.capability.level === 'manage')
const isUnit   = computed(() => props.capability.level === 'unit')
const isSelf   = computed(() => props.capability.level === 'self')
const isReview = computed(() => props.capability.level === 'review')
const isAdvisory = computed(() => props.capability.level === 'advisory')
const isReadOnly = computed(() => isReview.value || isAdvisory.value)

// ── My official time + lunch (self view only) — mirrors what the faculty
// member's own print sheet shows, sourced from their HR-approved work
// schedule (employee_schedules → teacher_official_times sync on approval). ──

const OFFICIAL_TIME_DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday']

function formatOfficialTime(time) {
  if (!time) return null
  const [h, m] = time.split(':').map(Number)
  const displayHour = h % 12 || 12
  return `${displayHour}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`
}

const myOfficialTimeRows = computed(() => {
  if (!props.myOfficialTimes) return []
  return OFFICIAL_TIME_DAYS.map(day => {
    const config = props.myOfficialTimes[day] ?? {}
    return {
      day,
      official: config.start && config.end
        ? `${formatOfficialTime(config.start)} – ${formatOfficialTime(config.end)}`
        : '—',
      lunch: config.lunch_start && config.lunch_end
        ? `${formatOfficialTime(config.lunch_start)} – ${formatOfficialTime(config.lunch_end)}`
        : '—',
    }
  })
})

// Class plotting/adjusting is open to CID/admin AND Academic Unit Heads — the
// server scopes a unit head to their own faculty. School-wide tools (AI
// Generate, Auto-Place, Submit to OCD) stay manage-only.
const canManageClasses = computed(() => isManage.value || isUnit.value)

// Shared styling for the header Tools dropdown items.
const toolItemClass = 'flex w-full items-center gap-2 px-4 py-2 text-left text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50 disabled:cursor-not-allowed'
const isMyPage = computed(() => props.pageMode === 'my')
const scheduleLocked = computed(() => !!props.approvalBatch?.locked)
const scheduleScopeLocks = computed(() => props.scheduleScopeLocks ?? [])
const scheduleLockScopes = [
  { value: 'section', label: 'Section', help: 'Protect one section only.' },
  { value: 'grade', label: 'Grade level', help: 'Protect every section in a grade.' },
  { value: 'whole', label: 'Whole schedule', help: 'Protect all sections in this term.' },
]
const scheduleLockManager = reactive({
  show: false,
  scope_type: 'section',
  section_id: null,
  grade_level: 7,
  saving: false,
})
const canCreateSelectedScopeLock = computed(() => !scheduleLockManager.saving
  && (scheduleLockManager.scope_type === 'whole'
    || (scheduleLockManager.scope_type === 'grade' && scheduleLockManager.grade_level)
    || (scheduleLockManager.scope_type === 'section' && scheduleLockManager.section_id)))

function scopeLockForSection(sectionId) {
  return props.scheduleScopeLocksBySection?.[sectionId] ?? null
}

function isSectionScopeLocked(sectionId) {
  return !!scopeLockForSection(sectionId)
}

function cardIsScopeLocked(groupId) {
  if (viewBy.value === 'section') return isSectionScopeLocked(groupId)
  return (byGroup.value?.[groupId] ?? []).some(entry => isSectionScopeLocked(entry.section_id ?? entry.section?.id))
}

function canUnlockScope(lock) {
  return !!lock && (props.scheduleLockActor?.is_admin || Number(lock.locked_by) === Number(props.scheduleLockActor?.id))
}

function scopeLockScopeLabel(lock) {
  return lock?.scope_type === 'whole' ? 'as part of the whole schedule'
    : lock?.scope_type === 'grade' ? `at Grade ${lock.grade_level} level`
      : 'for this section'
}

function scopeLockDescription(lock) {
  if (lock.scope_type === 'whole') return 'Whole schedule'
  if (lock.scope_type === 'grade') return `Grade ${lock.grade_level}`
  return lock.section_grade
    ? `Grade ${lock.section_grade} — ${lock.section_name ?? 'Section'}`
    : (lock.section_name ?? 'Section')
}

function formatScopeLockTime(value) {
  if (!value) return ''
  return new Date(value).toLocaleString('en-PH', {
    year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila',
  })
}

function scopeLockButtonTitle(groupId) {
  const lock = scopeLockForSection(groupId)
  if (!lock) return 'Lock this section'
  if (!canUnlockScope(lock)) return `Locked by ${lock.locked_by_name}; only that user or an Administrator can unlock it.`
  if (lock.scope_type !== 'section') return `This section is covered by a ${lock.scope_type} lock. Manage it from Section Locks.`
  return 'Unlock this section'
}

function openScheduleLockManager(sectionId = null) {
  scheduleLockManager.section_id = sectionId ? Number(sectionId) : (Number(filters.section_id) || null)
  scheduleLockManager.scope_type = scheduleLockManager.section_id ? 'section' : 'grade'
  const selectedSection = props.sections.find(section => Number(section.id) === Number(scheduleLockManager.section_id))
  scheduleLockManager.grade_level = Number(selectedSection?.levelid ?? gradeFilter.value ?? 7)
  scheduleLockManager.show = true
}

function refreshScheduleScopeLocks() {
  router.reload({ only: ['scheduleScopeLocks', 'scheduleScopeLocksBySection'], preserveScroll: true })
}

async function createScheduleScopeLock(scopeType, sectionId = null, gradeLevel = null) {
  scheduleLockManager.saving = true
  try {
    const { data } = await axios.post(route('faculty-loading.schedules.scope-locks.store'), {
      academic_term_id: Number(filters.term_id),
      scope_type: scopeType,
      section_id: scopeType === 'section' ? Number(sectionId) : null,
      grade_level: scopeType === 'grade' ? Number(gradeLevel) : null,
    })
    refreshScheduleScopeLocks()
    return data
  } catch (error) {
    await Swal.fire({ icon: 'error', title: 'Cannot lock schedule', text: scheduleBlockError(error) })
    return null
  } finally {
    scheduleLockManager.saving = false
  }
}

async function createSelectedScopeLock() {
  await createScheduleScopeLock(
    scheduleLockManager.scope_type,
    scheduleLockManager.section_id,
    scheduleLockManager.grade_level,
  )
}

async function unlockScheduleScope(lock) {
  if (!canUnlockScope(lock)) return
  const confirmation = await Swal.fire({
    icon: 'warning',
    title: `Unlock ${scopeLockDescription(lock)}?`,
    text: 'The affected section schedules can be modified again immediately.',
    showCancelButton: true,
    confirmButtonText: 'Unlock',
    confirmButtonColor: '#4f46e5',
  })
  if (!confirmation.isConfirmed) return
  scheduleLockManager.saving = true
  try {
    await axios.delete(route('faculty-loading.schedules.scope-locks.destroy', lock.id))
    refreshScheduleScopeLocks()
  } catch (error) {
    await Swal.fire({ icon: 'error', title: 'Cannot unlock schedule', text: scheduleBlockError(error) })
  } finally {
    scheduleLockManager.saving = false
  }
}

async function toggleSectionScopeLock(sectionId) {
  const lock = scopeLockForSection(sectionId)
  if (!lock) {
    await createScheduleScopeLock('section', sectionId)
    return
  }
  if (lock.scope_type !== 'section') {
    openScheduleLockManager(sectionId)
    return
  }
  if (!canUnlockScope(lock)) {
    await Swal.fire({ icon: 'info', title: 'Section is locked', text: scopeLockButtonTitle(sectionId) })
    return
  }
  await unlockScheduleScope(lock)
}
const canConforme = computed(() =>
  (isMyPage.value || isSelf.value)
  && props.approvalBatch?.status === 'approved'
  && !props.approvalBatch?.conforme_signed)
const approvalStatusLabel = computed(() => props.approvalBatch?.approval_type === 'swap_amendment'
  && props.approvalBatch?.status === 'pending_ocd'
  ? 'Swap amendment pending OCD approval. The official schedule remains unchanged.'
  : ({
  pending_ocd: 'Pending OCD approval. Editing is locked.',
  approved: 'Approved by OCD. The official schedule is locked.',
  returned: 'Returned to CID for revision.',
}[props.approvalBatch?.status] ?? props.approvalBatch?.status))
const approvalStatusClass = computed(() => ({
  pending_ocd: 'border-amber-200 bg-amber-50 text-amber-800',
  approved: 'border-emerald-200 bg-emerald-50 text-emerald-800',
  returned: 'border-red-200 bg-red-50 text-red-800',
}[props.approvalBatch?.status] ?? 'border-slate-200 bg-slate-50 text-slate-700'))

async function requestSignaturePin(title, confirmButtonText) {
  const result = await Swal.fire({
    title,
    input: 'password',
    inputLabel: 'Signature PIN',
    inputAttributes: { autocomplete: 'off', inputmode: 'numeric' },
    showCancelButton: true,
    confirmButtonText,
    inputValidator: value => value ? null : 'Enter your signature PIN.',
  })
  return result.isConfirmed ? result.value : null
}

async function submitSchedule() {
  const pin = await requestSignaturePin('Submit complete schedule to OCD?', 'Sign and submit')
  if (!pin) return
  router.post(route('faculty-loading.schedules.approval.submit', filters.term_id), { pin }, { preserveScroll: true })
}

async function signConforme() {
  const pin = await requestSignaturePin('Sign your individual faculty schedule Conforme?', 'Sign Conforme')
  if (!pin) return
  router.post(route('faculty-loading.schedules.approval.conforme', props.approvalBatch.id), { pin }, { preserveScroll: true })
}

const swapRequestModal = ref(false)
const swapReviewModal = ref(false)
const selectedSwapRequest = ref(null)
const swapCandidates = ref([])
const swapCandidatesLoading = ref(false)
const swapCandidatesLoaded = ref(false)
const openSwapRequests = computed(() => props.swapRequests.filter(r => ['pending', 'recommended', 'pending_ocd'].includes(r.status)))
const swapRequests = computed(() => props.swapRequests)
const requestableSchedules = computed(() => props.schedules.filter(s => s.entry_type === 'class' && s.status !== 'cancelled'))
const swapRequestForm = useForm({
  source_schedule_id: null,
  reason: '',
  preferred_day: '',
  preferred_start_time: '',
  preferred_end_time: '',
})

function openSwapRequest() {
  swapRequestForm.reset()
  swapRequestModal.value = true
}

function submitSwapRequest() {
  if (!swapRequestForm.source_schedule_id) return
  swapRequestForm.post(route('faculty-loading.schedules.swap-requests.store', swapRequestForm.source_schedule_id), {
    preserveScroll: true,
    onSuccess: () => { swapRequestModal.value = false },
  })
}

function cancelSwapRequest(request) {
  router.post(route('faculty-loading.schedules.swap-requests.cancel', request.id), {}, {
    preserveScroll: true,
    onSuccess: () => { swapRequestModal.value = false },
  })
}

function selectSwapRequest(request) {
  selectedSwapRequest.value = request
  swapCandidates.value = []
  swapCandidatesLoaded.value = false
}

async function findSwapCandidates() {
  if (!selectedSwapRequest.value) return
  swapCandidatesLoading.value = true
  try {
    const { data } = await axios.get(route('faculty-loading.schedules.swap-requests.candidates', selectedSwapRequest.value.id))
    swapCandidates.value = data.candidates ?? []
    swapCandidatesLoaded.value = true
  } catch (error) {
    Swal.fire({ icon: 'error', title: 'Unable to find swaps', text: error.response?.data?.message ?? 'The request could not be evaluated.' })
  } finally {
    swapCandidatesLoading.value = false
  }
}

async function applySwapCandidate(candidate) {
  let pin = null
  if (props.approvalBatch?.status === 'approved') {
    pin = await requestSignaturePin('Submit this swap amendment to OCD?', 'Sign and submit')
    if (!pin) return
  }
  const result = await Swal.fire({
    icon: 'question',
    title: candidate.type === 'vacant_slot' ? 'Move to this vacant slot?' : 'Apply this schedule swap?',
    text: props.approvalBatch?.status === 'approved' ? 'The official schedule will change only after OCD approval.' : 'Both schedules will be revalidated before saving.',
    showCancelButton: true,
    confirmButtonText: props.approvalBatch?.status === 'approved' ? 'Submit amendment' : 'Apply',
  })
  if (!result.isConfirmed) return
  router.post(route('faculty-loading.schedules.swap-requests.apply', selectedSwapRequest.value.id), {
    candidate_id: candidate.id,
    pin,
  }, { preserveScroll: true, onSuccess: closeSwapReview })
}

function declineSwapRequest() {
  router.post(route('faculty-loading.schedules.swap-requests.decline', selectedSwapRequest.value.id), {}, {
    preserveScroll: true,
    onSuccess: closeSwapReview,
  })
}

function closeSwapReview() {
  swapReviewModal.value = false
  selectedSwapRequest.value = null
  swapCandidates.value = []
  swapCandidatesLoaded.value = false
}

// ── Schedule Versions ────────────────────────────────────────────────────────

const versionsModal      = ref(false)
const versions            = ref([])
const versionsLoading     = ref(false)
const selectedVersionIds  = ref([])
const compareResult       = ref(null)
const compareLoading      = ref(false)
const compareLabelA       = ref('')
const compareLabelB       = ref('')
const saveVersionModal    = ref(false)
const versionForm = useForm({ academic_term_id: null, label: '', notes: '' })

// ── Recently Removed (recovery for a wrongfully dropped schedule) ────────────

const removedModal = ref(false)

/** The "x" on a placed block — soft-removes it (backend cancels first, it's
 *  only hard-deleted the second time), so this is always recoverable from
 *  the "Removed" panel until someone explicitly deletes it permanently. */
function onEventRemove(s) {
  if (scheduleLocked.value || !s.can_edit || isSectionScopeLocked(s.section_id ?? s.section?.id)) return
  const scienceCoreNote = s.is_science_core_section
    ? ' This is a shared Science Core slot — other sections keep their own schedule and won\'t be affected.'
    : ''
  Swal.fire({
    icon: 'warning',
    title: 'Remove this schedule?',
    text: `${s.subject?.name ?? s.subject?.code ?? 'This class'} · ${s.day_of_week} ${fmtTime(s.start_time)}–${fmtTime(s.end_time)} `
      + `will come off the calendar. You can restore it from "Removed" before it's permanently deleted.${scienceCoreNote}`,
    showCancelButton: true,
    confirmButtonText: 'Remove',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.delete(route('faculty-loading.schedules.destroy', s.id), { preserveScroll: true })
  })
}

function restoreSchedule(s) {
  router.post(route('faculty-loading.schedules.restore', s.id), {}, { preserveScroll: true })
}

function deleteScheduleForever(s) {
  Swal.fire({
    icon: 'warning',
    title: 'Permanently delete this schedule?',
    text: 'This cannot be undone.',
    showCancelButton: true,
    confirmButtonText: 'Delete Permanently',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.delete(route('faculty-loading.schedules.destroy', s.id), { preserveScroll: true })
  })
}

async function openVersions() {
  versionsModal.value = true
  compareResult.value = null
  selectedVersionIds.value = []
  await fetchVersions()
}

function closeVersions() {
  versionsModal.value = false
  compareResult.value = null
  selectedVersionIds.value = []
}

async function fetchVersions() {
  if (!filters.term_id) return
  versionsLoading.value = true
  try {
    const { data } = await axios.get(route('faculty-loading.schedules.versions.index'), {
      params: { academic_term_id: filters.term_id },
    })
    versions.value = data
  } finally {
    versionsLoading.value = false
  }
}

function submitVersion() {
  versionForm.academic_term_id = filters.term_id
  versionForm.post(route('faculty-loading.schedules.versions.store'), {
    preserveScroll: true,
    onSuccess: async () => {
      saveVersionModal.value = false
      versionForm.reset()
      await fetchVersions()
    },
  })
}

function toggleVersionSelect(id) {
  const i = selectedVersionIds.value.indexOf(id)
  if (i !== -1) {
    selectedVersionIds.value.splice(i, 1)
    return
  }
  if (selectedVersionIds.value.length >= 2) {
    selectedVersionIds.value.shift()
  }
  selectedVersionIds.value.push(id)
}

async function runCompare(versionAId, versionBId, labelA, labelB) {
  compareLoading.value = true
  compareResult.value = null
  try {
    const { data } = await axios.post(route('faculty-loading.schedules.versions.compare'), {
      academic_term_id: filters.term_id,
      version_a_id: versionAId,
      version_b_id: versionBId,
    })
    compareResult.value = data
    compareLabelA.value = labelA
    compareLabelB.value = labelB
  } finally {
    compareLoading.value = false
  }
}

function compareVersion(v) {
  selectedVersionIds.value = [v.id]
  runCompare(v.id, null, v.label, 'Current (live)')
}

function compareSelected() {
  if (selectedVersionIds.value.length !== 2) return
  const [aId, bId] = selectedVersionIds.value
  const a = versions.value.find((v) => v.id === aId)
  const b = versions.value.find((v) => v.id === bId)
  runCompare(aId, bId, a?.label ?? 'A', b?.label ?? 'B')
}

function restoreVersion(v) {
  Swal.fire({
    icon: 'warning',
    title: `Restore "${v.label}"?`,
    text: 'This replaces the current tentative schedule with this version. Any changes since not saved in a version will be lost.',
    showCancelButton: true,
    confirmButtonText: 'Restore',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.post(route('faculty-loading.schedules.versions.restore', v.id), {}, {
      preserveScroll: true,
      onSuccess: () => { closeVersions(); router.reload({ only: ['schedules'] }) },
    })
  })
}

function deleteVersion(v) {
  Swal.fire({
    icon: 'warning',
    title: `Delete "${v.label}"?`,
    text: 'This only removes the saved checkpoint — it does not change the live schedule.',
    showCancelButton: true,
    confirmButtonText: 'Delete',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.delete(route('faculty-loading.schedules.versions.destroy', v.id), {
      preserveScroll: true,
      onSuccess: fetchVersions,
    })
  })
}

function swapStatusLabel(status) {
  return ({ pending: 'Pending', recommended: 'Reviewed', pending_ocd: 'Pending OCD', applied: 'Applied', declined: 'Declined', cancelled: 'Cancelled' })[status] ?? status
}

function swapStatusClass(status) {
  if (status === 'applied') return 'text-emerald-700'
  if (status === 'pending_ocd' || status === 'pending') return 'text-amber-700'
  if (status === 'declined' || status === 'cancelled') return 'text-red-600'
  return 'text-slate-600'
}

const pageTitle = computed(() =>
  isMyPage.value ? 'My Faculty Schedule' : (isSelf.value ? 'My Schedule' : (isAdvisory.value ? 'Section Schedules' : 'Class Schedules')))
const pageSubtitle = computed(() =>
  isAdvisory.value
    ? 'Read-only schedules for your assigned advisory sections'
    : scheduleLocked.value
    ? 'Official term schedule — editing is locked during or after OCD approval'
    : isMyPage.value
    ? 'Your weekly timetable — plotted classes are view-only; click a free slot to add your own blocks'
    : (isSelf.value
        ? 'Your weekly timetable — add non-teaching blocks to your free time'
        : 'Weekly timetable by section — click any empty slot to add'))

const NON_TEACHING_CATEGORIES = [
  { value: 'consultation', label: 'Consultation Hours' },
  { value: 'research',     label: 'Research Block' },
  { value: 'advising',     label: 'Student Advising' },
  { value: 'office_hours', label: 'Office Hours' },
  { value: 'meeting',      label: 'Meeting' },
  // Section-activity vocabulary — non-class entries plotted on a section's
  // calendar (usually section-wide, i.e. no faculty).
  { value: 'exam',         label: 'Exam' },
  { value: 'assembly',     label: 'Assembly' },
  { value: 'homeroom',     label: 'Homeroom' },
  { value: 'club_org',     label: 'Club / Org Time' },
  { value: 'event',        label: 'School Event' },
  { value: 'activity',     label: 'Activity' },
  { value: 'other',        label: 'Other' },
]

// ── Filters ──────────────────────────────────────────────────────────────────

const filters = reactive({
  term_id:    props.filters.term_id    ?? props.currentTerm?.id ?? null,
  section_id: props.filters.section_id ?? null,
  faculty_id: props.filters.faculty_id ?? null,
})

function applyFilters() {
  moveHistory.value = []
  const target = isMyPage.value ? 'faculty-loading.my-schedule' : 'faculty-loading.schedules.index'
  router.get(route(target), filters, { preserveState: true })
}

// ── View mode (group calendar cards by section or by faculty) ────────────────

const viewBy = ref(
  // Unit heads and self-mode users live on faculty-grouped calendars; section
  // cards would only show the partial subset their reach allows.
  ['self', 'unit'].includes(props.capability.level) || props.filters.faculty_id ? 'faculty' : 'section'
)

const GRADE_LEVELS = [7, 8, 9, 10, 11, 12]
const gradeFilter = ref(null)
const subjectFilter = ref(null)

/** Grade and Subject views are read-only overviews — no drag/drop, no quick-
 *  create, and (per groupsWithSchedules below) no placeholder cards for a
 *  group that only has unplaced loads and zero actual schedules yet. */
const isOverviewMode = computed(() => viewBy.value === 'grade' || viewBy.value === 'subject')

function setViewBy(mode) {
  if (viewBy.value === mode) return
  viewBy.value = mode
  if (mode === 'section') {
    filters.faculty_id = null
  } else if (mode === 'faculty') {
    filters.section_id = null
  } else {
    filters.section_id = null
    filters.faculty_id = null
  }
  applyFilters()
}

// ── Grouping ─────────────────────────────────────────────────────────────────

/** Schedules feeding the grouping logic. "By Year Level" narrows to elective
 *  and Science Core sessions only (and optionally one grade) — a cross-
 *  section overview of both. "By Subject" narrows to teaching sessions of one
 *  subject (all, not just electives) — non-teaching blocks have no subject
 *  and are excluded. */
const displaySchedules = computed(() => {
  // Cancelled rows (removed via the calendar's "x") no longer occupy a grid
  // slot — they live in the "Removed" recovery list instead, see recentlyRemoved.
  const base = props.schedules.filter(s => s.status !== 'cancelled')
  if (viewBy.value === 'grade') {
    return base.filter(s =>
      (s.subject?.is_elective || s.is_elective_section || s.subject?.is_science_core || s.is_science_core_section)
      && (gradeFilter.value == null || s.grade_level === gradeFilter.value)
    )
  }
  if (viewBy.value === 'subject') {
    return base.filter(s =>
      s.entry_type !== 'non_teaching' && s.subject && (subjectFilter.value == null || s.subject.id === subjectFilter.value)
    )
  }
  return base
})

/** Cancelled class rows for the current filtered view — the recovery list
 *  behind the "Removed" button. Non-teaching blocks are hard-deleted on
 *  removal (no load/audit linkage to keep), so they never appear here. */
const recentlyRemoved = computed(() =>
  props.schedules.filter(s => s.entry_type === 'class' && s.status === 'cancelled')
)

/** Group key for a schedule row, depending on the active view mode. */
function groupKeyOf(s) {
  if (viewBy.value === 'grade') return s.grade_level
  if (viewBy.value === 'subject') return s.subject?.id ?? null
  return viewBy.value === 'faculty' ? (s.faculty?.id ?? 'unassigned') : s.section_id
}

/** { groupId: [schedules] } */
const byGroup = computed(() => {
  const map = {}
  for (const s of displaySchedules.value) {
    const k = groupKeyOf(s)
    if (!map[k]) map[k] = []
    map[k].push(s)
  }
  return map
})

/** Group IDs in display order (backend already sorted by grade + name + day + time) */
const groupsWithSchedules = computed(() => {
  const seen = []
  for (const s of displaySchedules.value) {
    const k = groupKeyOf(s)
    // null keys (sectionless/gradeless rows, e.g. non-teaching blocks) never
    // get a card — they belong to the By Faculty view
    if (k != null && !seen.includes(k)) seen.push(k)
  }
  // Sections/faculty with unplaced loads but zero schedules yet still need a
  // calendar card to render so there's somewhere to drop the tray chip. Not
  // applicable in overview modes (Grade/Subject) — those are read-only, no
  // drop target, and their unplaced loads aren't filtered the same way.
  if (!isOverviewMode.value) {
    for (const load of props.unplacedLoads) {
      const k = viewBy.value === 'faculty' ? (load.faculty?.id ?? 'unassigned') : load.section_id
      if (k != null && !seen.includes(k)) seen.push(k)
    }
  }
  if (viewBy.value === 'grade') {
    seen.sort((a, b) => a - b)
  } else if (viewBy.value === 'subject') {
    seen.sort((a, b) => subjectLabel(a).localeCompare(subjectLabel(b)))
  } else if (viewBy.value === 'section') {
    // Homeroom sections keep their grade+name order; synthetic Science Core
    // (SCI-*) sections drop below them, and synthetic elective (ELEC-*)
    // sections drop to the very bottom, each under their own heading.
    // Array.sort is stable, so the 0-comparison preserves the backend order
    // within groups.
    const tierOf = (g) => isElectiveGroup(g) ? 2 : (isScienceCoreGroup(g) ? 1 : 0)
    seen.sort((a, b) => tierOf(a) - tierOf(b))
  } else if (viewBy.value === 'faculty') {
    // Group by Division/Office (the live Data Management assignment) instead
    // of leaving faculty in whatever order their first schedule row happened
    // to appear — unassigned faculty sort last.
    seen.sort((a, b) => {
      const ka = facultySortKey(a)
      const kb = facultySortKey(b)
      return ka < kb ? -1 : (ka > kb ? 1 : 0)
    })
  }
  return seen
})

/** Division/Office lookup key for a faculty id — missing division/office
 *  sorts after any real name so "Unassigned" naturally lands last. */
function facultySortKey(facultyId) {
  const unassignedSentinel = String.fromCharCode(0xFFFF)
  const info     = props.faculty.find(f => String(f.id) === String(facultyId))
  const division = info?.division_name || unassignedSentinel
  const office   = info?.office_name || unassignedSentinel
  const name     = info?.name ?? groupHeaderInfo(facultyId).faculty_name ?? ''
  return `${division} ${office} ${name}`
}

/** Division/Office label shown as a section divider above a faculty card. */
function facultyUnitLabel(facultyId) {
  const info  = props.faculty.find(f => String(f.id) === String(facultyId))
  const parts = [info?.division_name, info?.office_name].filter(Boolean)
  return parts.length ? parts.join(' — ') : 'Unassigned'
}

/** True when this is the first card of a new Division/Office group (faculty view only). */
function shouldShowUnitHeader(facultyId) {
  if (viewBy.value !== 'faculty') return false
  const list = groupsWithSchedules.value
  const idx  = list.indexOf(facultyId)
  return idx === 0 || facultyUnitLabel(list[idx - 1]) !== facultyUnitLabel(facultyId)
}

/** True on the first elective (ELEC-*) card in By-Section view — renders the
 *  "Electives" divider that separates them from the cards above. */
function shouldShowElectiveHeader(groupId) {
  if (!isElectiveGroup(groupId)) return false
  const list = groupsWithSchedules.value
  const idx  = list.indexOf(groupId)
  return idx === 0 || !isElectiveGroup(list[idx - 1])
}

/** True on the first Science Core (SCI-*) card in By-Section view — renders
 *  the "Science Core" divider that separates them from the homeroom sections
 *  above (and from Electives below, which sort after Science Core). */
function shouldShowScienceCoreHeader(groupId) {
  if (!isScienceCoreGroup(groupId)) return false
  const list = groupsWithSchedules.value
  const idx  = list.indexOf(groupId)
  return idx === 0 || !isScienceCoreGroup(list[idx - 1])
}

/** { groupId: [unplacedLoads] } — grouped the same way calendar cards are.
 *  Grade view only surfaces electives (that view is an Electives-only
 *  overview). Grade/Subject never add new cards — they stay read-only, no
 *  drop target, so a subject/grade with zero schedules shows no unplaced
 *  count anywhere in that view (only Section/Faculty guarantee full coverage). */
const unplacedByGroup = computed(() => {
  const map = {}
  for (const load of props.unplacedLoads) {
    let k
    if (viewBy.value === 'grade') {
      if (!load.subject?.is_elective) continue
      k = load.grade_level
    } else if (viewBy.value === 'subject') {
      k = load.subject?.id
    } else if (viewBy.value === 'faculty') {
      k = load.faculty?.id ?? 'unassigned'
    } else {
      k = load.section_id
    }
    if (!map[k]) map[k] = []
    map[k].push(load)
  }
  return map
})

const expandedUnplacedGroups = ref(new Set())
function toggleUnplacedExpanded(groupId) {
  const next = new Set(expandedUnplacedGroups.value)
  next.has(groupId) ? next.delete(groupId) : next.add(groupId)
  expandedUnplacedGroups.value = next
}
function isUnplacedExpanded(groupId) {
  return expandedUnplacedGroups.value.has(groupId)
}
/** Unplaced chips to render for a card — capped at 4 unless expanded. */
function visibleUnplaced(groupId) {
  const list = unplacedByGroup.value[groupId] ?? []
  return (list.length <= 4 || isUnplacedExpanded(groupId)) ? list : list.slice(0, 4)
}
/** The dimension NOT already shown by the card's own header. */
function unplacedGradeSectionLabel(load) {
  return viewBy.value === 'grade' ? load.section_name : `G${load.grade_level} ${load.section_name}`
}

/** Header info for a group card — falls back to an unplaced-load entry when
 *  the group has no schedules yet (brand-new section/faculty with no slots). */
function groupHeaderInfo(groupId) {
  const fromSchedule = byGroup.value[groupId]?.[0]
  if (fromSchedule) {
    return {
      grade_level:  fromSchedule.grade_level,
      section_name: fromSchedule.section_name,
      faculty_name: fromSchedule.faculty?.name ?? 'Unassigned / TBA',
      is_elective_section: fromSchedule.is_elective_section ?? false,
      is_science_core_section: fromSchedule.is_science_core_section ?? false,
    }
  }
  const fromLoad = props.unplacedLoads.find(l =>
    (viewBy.value === 'faculty' ? l.faculty?.id : l.section_id) === groupId
  )
  return {
    grade_level:  fromLoad?.grade_level,
    section_name: fromLoad?.section_name,
    faculty_name: fromLoad?.faculty?.name ?? 'Unassigned / TBA',
    is_elective_section: (fromLoad?.section_name ?? '').startsWith('ELEC-'),
    is_science_core_section: (fromLoad?.section_name ?? '').startsWith('SCI-'),
  }
}

/** True when a By-Section group is a synthetic elective (ELEC-*) section. */
function isElectiveGroup(groupId) {
  return viewBy.value === 'section' && groupHeaderInfo(groupId).is_elective_section === true
}

/** True when a By-Section group is a synthetic Science Core (SCI-*) section. */
function isScienceCoreGroup(groupId) {
  return viewBy.value === 'section' && groupHeaderInfo(groupId).is_science_core_section === true
}

/** Blocked-period/class-hours config for a column's day, resolved by that
 *  column's actual grade — recess/lunch/homeroom/wellness/ALP all vary by
 *  grade, so this can't be a single flat per-day overlay. */
function dayConfigFor(groupId, day) {
  const grade = viewBy.value === 'grade' ? groupId : groupHeaderInfo(groupId).grade_level

  // By-Section cards, any weekday, get their Lunch and Recess bands tagged
  // as section-editable (own popover, not the grade-wide drag) regardless of
  // whether this section has an override yet on that day — clicking it is
  // how one gets set for the first time. Every other band/view is unaffected.
  if (viewBy.value === 'section') {
    const base = props.dayConfigsBySection?.[groupId]?.[day] ?? props.dayConfigsByGrade?.[grade]?.[day]
    if (!base) return base
    const adviserName = sectionAdviserName(groupId)
    return {
      ...base,
      blocked: (base.blocked ?? []).map(b => {
        if (b.type === 'LUNCH' || b.type === 'RECESS' || b.type === 'WHITE_SPACE' || b.type === 'WELLNESS') {
          return { ...b, sectionEditable: groupId }
        }
        if ((b.type === 'HOMEROOM' || b.type === 'ADVISING') && adviserName) {
          return { ...b, adviser_name: adviserName }
        }
        return b
      }),
    }
  }

  const base = props.dayConfigsByGrade?.[grade]?.[day]

  // The faculty-grouped calendar (By Faculty, and "My Schedule" — both use
  // viewBy 'faculty', see the ref below) must not show Wellness/White Space/
  // Consultation: those are section/grade bell-schedule concepts a CID Chief
  // sets, not a faculty member's own — faculty have (or will have) their own
  // separate mechanism for this instead. Recess is excluded too — it's a
  // student break faculty are not required to observe (unlike Flag Ceremony
  // and Homeroom, which faculty attend/supervise). Every other band is
  // unaffected.
  //
  // Lunch specifically is replaced (not just filtered) with a band built
  // from this teacher's OWN HR-approved official time — a faculty member can
  // teach several grades with different lunch windows, so the borrowed
  // grade's Lunch band would often be wrong for them. No band is added for a
  // day with no lunch recorded (nullable by design). This band carries no
  // `write`/`sectionEditable` marker, so isBandDraggable/isBandClickable
  // treat it as display-only automatically — official time changes go
  // through My Work Schedule, not a calendar drag.
  if (viewBy.value === 'faculty') {
    const filteredBlocked = (base?.blocked ?? []).filter(b => ! ['WHITE_SPACE', 'WELLNESS', 'CONSULT', 'LUNCH', 'RECESS'].includes(b.type))
    const lunch = props.officialTimesByFaculty?.[groupId]?.[day]
    if (lunch?.lunch_start && lunch?.lunch_end) {
      filteredBlocked.push({ type: 'LUNCH', label: 'Lunch', start: lunch.lunch_start, end: lunch.lunch_end })
    }
    if (!base && filteredBlocked.length === 0) return base
    return {
      ...(base ?? {}),
      blocked: filteredBlocked,
    }
  }

  return base
}

/** { groupId: { day: [schedules] } } */
const byGroupDay = computed(() => {
  const map = {}
  for (const s of displaySchedules.value) {
    const k = groupKeyOf(s)
    if (!map[k]) map[k] = {}
    if (!map[k][s.day_of_week]) map[k][s.day_of_week] = []
    map[k][s.day_of_week].push(s)
  }
  return map
})

/** { day: [schedules] } — used by the drag-over conflict pre-check so it
 *  only scans the one day under the pointer instead of every schedule. */
const schedulesByDay = computed(() => {
  const map = {}
  for (const s of props.schedules) {
    if (!map[s.day_of_week]) map[s.day_of_week] = []
    map[s.day_of_week].push(s)
  }
  return map
})

/** Unique subjects for the legend of a given group */
function subjectsInGroup(groupId) {
  const seen = new Map()
  for (const s of (byGroup.value[groupId] ?? [])) {
    if (s.subject && !seen.has(s.subject.id)) seen.set(s.subject.id, s.subject)
  }
  return [...seen.values()]
}

/** Text shown inside an event block for the dimension that ISN'T the grouping axis. */
function secondaryLabel(s) {
  if (s.entry_type === 'non_teaching') {
    const cat = NON_TEACHING_CATEGORIES.find(c => c.value === s.category)?.label ?? 'Non-teaching'
    if (viewBy.value === 'faculty') return s.section_name ?? cat
    return s.faculty?.name ?? cat
  }
  if (viewBy.value === 'grade') return `${s.section_name} · ${s.faculty?.name ?? 'TBA'}`
  if (viewBy.value === 'subject') return `G${s.grade_level} ${s.section_name} · ${s.faculty?.name ?? 'TBA'}`
  return viewBy.value === 'faculty'
    ? `G${s.grade_level} ${s.section_name}`
    : (s.faculty?.name ?? 'TBA')
}

// ── Calendar helpers ─────────────────────────────────────────────────────────

function timeToMin(t) {
  if (!t) return 0
  const parts = t.split(':')
  return parseInt(parts[0]) * 60 + parseInt(parts[1])
}

// ── ScheduleCalendarCard prop builders ────────────────────────────────────────
// The grid itself now lives in the shared component; these just shape this
// page's per-group state into the plain props/objects it expects.

/** Card heading text for a group, matching the old inline template branches. */
function cardTitle(groupId) {
  if (viewBy.value === 'grade') return `Grade ${groupId} — Electives & Science Core`
  if (viewBy.value === 'subject') return subjectLabel(groupId)
  return viewBy.value === 'faculty' ? groupHeaderInfo(groupId).faculty_name : groupHeaderInfo(groupId).section_name
}

function sectionAdviserName(groupId) {
  if (viewBy.value !== 'section') return null
  return props.sections.find(section => String(section.id) === String(groupId))?.adviser_name ?? null
}

/** Batch print — every section (or faculty) with schedules this term, one
 *  document with one sheet per page. Honors a specific section/faculty filter. */
function printAll() {
  if (!filters.term_id) return

  const params = { type: viewBy.value, term_id: filters.term_id }
  if (viewBy.value === 'section' && filters.section_id) params.section_id = filters.section_id
  if (viewBy.value === 'faculty' && filters.faculty_id) params.faculty_id = filters.faculty_id

  window.open(route('faculty-loading.schedules.print-batch', params), '_blank', 'noopener')
}

function printUrlForGroup(groupId) {
  if (!filters.term_id) return null

  if (viewBy.value === 'section' && (isManage.value || isAdvisory.value) && groupId) {
    return route('faculty-loading.schedules.sections.print', {
      section: groupId,
      term_id: filters.term_id,
    })
  }

  if (viewBy.value === 'faculty' && groupId && groupId !== 'unassigned') {
    return route('faculty-loading.schedules.faculty.print', {
      faculty: groupId,
      term_id: filters.term_id,
    })
  }

  return null
}

/** "CODE — Name" for a subject id, sourced from the page's subject catalog
 *  (not from a schedule row) so it's stable even for a subject with no
 *  sessions placed yet. */
function subjectLabel(subjectId) {
  const s = props.subjects.find(x => String(x.id) === String(subjectId))
  return s ? `${s.code} — ${s.name}` : `Subject ${subjectId}`
}

/** { Monday: [schedule, ...], ... } for one card, with secondary_label
 *  pre-resolved since the component doesn't know about viewBy. */
function cardEventsByDay(groupId) {
  const byDay = byGroupDay.value[groupId] ?? {}
  const out = {}
  for (const day of WEEKDAYS) {
    out[day] = (byDay[day] ?? []).map(s => ({ ...s, secondary_label: secondaryLabel(s) }))
  }
  return out
}

/** { Monday: {start,end,blocked}, ... } for one card. */
function dayConfigsForGroup(groupId) {
  // The "Electives"/"Science Core" bands mark the released window on a
  // homeroom section card only. Everywhere else it's wrong or redundant:
  // elective/science-core cards themselves already show the real classes in
  // that window, and a faculty card isn't a section at all.
  const showBand = viewBy.value === 'section' && !isElectiveGroup(groupId) && !isScienceCoreGroup(groupId)
  const out = {}
  for (const day of WEEKDAYS) {
    const cfg = dayConfigFor(groupId, day)
    out[day] = !showBand && cfg ? { ...cfg, electives: [], scienceCore: [] } : cfg
  }
  return out
}

// ── Blocked-band bell-schedule editing (drag/resize + Activity popover) ──────
//
// The gray "blocked" bands (Flag Ceremony, Homeroom, Recess, Lunch,
// Consultation, Wellness, Flag Retreat, Activity/ALP) are shared per grade+day
// timetables, not per-card data — dragging one on a Section/Faculty/Subject
// card edits the SAME underlying constant every other section of that grade
// shares. Server attaches a `write` descriptor to each band (only when the
// signed-in user may edit it) telling us exactly what to PATCH:
//   { kind: 'timetable', key }              — literal row, PATCH the full array
//   { kind: 'setting', key }                — single window setting
//   { kind: 'activity', grade, group, full_wed } — composite, needs a popover
//
// canEditBlockedFor() additionally only allows it when the card resolves to
// exactly one grade — Grade-Level and Section cards always do; Faculty/
// Subject cards only when every schedule in the group agrees on grade_level
// (a teacher who teaches two grades would otherwise silently edit whichever
// grade happened to be first).

const BLOCKED_SNAP_MIN = 5

function singleGradeFor(groupId) {
  if (viewBy.value === 'grade') return Number(groupId)
  if (viewBy.value === 'section') return groupHeaderInfo(groupId).grade_level ?? null

  const rows = byGroup.value[groupId] ?? []
  if (!rows.length) return groupHeaderInfo(groupId).grade_level ?? null
  const grades = new Set(rows.map(s => s.grade_level))
  return grades.size === 1 ? [...grades][0] : null
}

function canEditBlockedFor(groupId) {
  return props.canEditBellSchedule && !scheduleLocked.value && singleGradeFor(groupId) !== null
}

/** { groupId, grade, day, band, edge, rect, origStart, origEnd, grabOffsetMin, startMin, endMin } */
const blockedDrag = ref(null)
const blockedSaving = ref(false)

const blockedDragPreview = computed(() => {
  const d = blockedDrag.value
  if (!d) return null
  return { day: d.day, start: minToTime(d.startMin), end: minToTime(d.endMin) }
})

function snapBlocked(min) {
  return Math.round(min / BLOCKED_SNAP_MIN) * BLOCKED_SNAP_MIN
}

function onBlockedMouseDown(e, groupId, day, band, edge) {
  if (e.button !== 0 || blockedSaving.value) return
  const grade = singleGradeFor(groupId)
  if (grade === null || !band.write) return

  const columnEl = e.target.closest('[data-daycol]')
  if (!columnEl) return
  const rect = columnEl.getBoundingClientRect()

  const origStart = timeToMin(band.start)
  const origEnd   = timeToMin(band.end)
  const pointerMin = CAL_START + (e.clientY - rect.top) / SCALE

  blockedDrag.value = {
    groupId, grade, day, band, edge, rect, origStart, origEnd,
    // 'move': offset between the pointer and the band's current start, so the
    // band doesn't jump to be centered on the pointer the instant it's grabbed.
    grabOffsetMin: edge === 'move' ? pointerMin - origStart : 0,
    startMin: origStart,
    endMin:   origEnd,
  }
  window.addEventListener('mousemove', onBlockedDragMove)
  window.addEventListener('mouseup', onBlockedDragEnd)
}

function onBlockedDragMove(e) {
  const d = blockedDrag.value
  if (!d) return
  const pointerMin = CAL_START + (e.clientY - d.rect.top) / SCALE

  if (d.edge === 'move') {
    const duration = d.origEnd - d.origStart
    let newStart = snapBlocked(pointerMin - d.grabOffsetMin)
    newStart = Math.max(CAL_START, Math.min(CAL_END - duration, newStart))
    d.startMin = newStart
    d.endMin   = newStart + duration
  } else if (d.edge === 'top') {
    d.startMin = Math.max(CAL_START, Math.min(d.origEnd - BLOCKED_SNAP_MIN, snapBlocked(pointerMin)))
  } else {
    d.endMin = Math.min(CAL_END, Math.max(d.origStart + BLOCKED_SNAP_MIN, snapBlocked(pointerMin)))
  }
}

async function onBlockedDragEnd() {
  window.removeEventListener('mousemove', onBlockedDragMove)
  window.removeEventListener('mouseup', onBlockedDragEnd)
  const d = blockedDrag.value
  blockedDrag.value = null
  if (!d) return

  const newStart = minToTime(d.startMin)
  const newEnd   = minToTime(d.endMin)
  if (newStart === d.band.start && newEnd === d.band.end) return

  await commitBlockedChange(d.grade, d.day, d.band, newStart, newEnd)
}

async function commitBlockedChange(grade, day, band, newStart, newEnd) {
  const confirmed = await Swal.fire({
    title: `Move "${band.label}"?`,
    html: `This changes <b>Grade ${grade}'s ${day}</b> schedule for <b>every section</b> — `
      + `future generations only, already-placed classes won't move.<br><br>`
      + `New time: <b>${newStart}–${newEnd}</b>`,
    icon: 'warning', showCancelButton: true, confirmButtonText: 'Save',
  })
  if (!confirmed.isConfirmed) return

  blockedSaving.value = true
  try {
    if (band.write.kind === 'timetable') {
      await saveTimetableBand(band, newStart, newEnd)
    } else if (band.write.kind === 'setting') {
      await axios.post(route('faculty-loading.bell-schedule.setting.update'), {
        setting_key: band.write.key,
        value: { start: newStart, end: newEnd },
        academic_term_id: filters.term_id,
      })
    }
    await router.reload({ only: ['dayConfigsByGrade', 'bellScheduleTimetables'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', err.response?.data?.message ?? err.message ?? 'Please try again.', 'error')
  } finally {
    blockedSaving.value = false
  }
}

/** Locates the matching row in the full timetable and splices in the new time. */
async function saveTimetableBand(band, newStart, newEnd) {
  const key = band.write.key
  const rows = (props.bellScheduleTimetables?.[key] ?? []).map(r => ({ ...r }))
  const idx = rows.findIndex(r => r.type === band.type && r.start === band.start && r.end === band.end)
  if (idx === -1) {
    throw new Error('Could not locate that block in the current bell schedule — please refresh and try again.')
  }
  rows[idx] = { ...rows[idx], start: newStart, end: newEnd }

  await axios.post(route('faculty-loading.bell-schedule.update'), {
    timetable_key: key,
    rows,
    academic_term_id: filters.term_id,
  })
}

// ── Activity/ALP band — composite, edited via a small popover instead of a
// single ambiguous drag (its displayed start is min(cutoff, ALP start), which
// can legitimately be two different stored values — see bandWriteDescriptor()).

const activityPopover = ref(null)
const activityEl = ref(null)

function onBlockedClick(e, groupId, day, band) {
  if (band.type === 'WHITE_SPACE') {
    openWhiteSpacePopover(e, groupId, band, day)
    return
  }

  if (band.type === 'CONSULT') {
    openConsultationPopover(e, groupId, day)
    return
  }

  if (band.type === 'WELLNESS') {
    openWellnessPopover(e, groupId, band, day)
    return
  }

  if (band.sectionEditable) {
    if (band.type === 'RECESS') {
      openSectionRecessPopover(e, groupId, band, day)
    } else {
      openSectionLunchPopover(e, groupId, band, day)
    }
    return
  }

  const grade = singleGradeFor(groupId)
  if (grade === null || band.write?.kind !== 'activity' || blockedSaving.value) return

  const { group, full_wed: fullWed } = band.write
  const cutoffMap  = props.bellScheduleSettings?.WEDNESDAY_ACTIVITY_START ?? {}
  const alpByGrade = props.bellScheduleSettings?.WEDNESDAY_ALP_BY_GRADE ?? {}
  const alpDefault = props.bellScheduleSettings?.WEDNESDAY_ALP ?? { start: '15:10', end: '17:00' }
  const alp = alpByGrade[grade] ?? alpDefault

  const W = 300, H = 280
  activityPopover.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    grade, group, day, fullWed,
    cutoff:   cutoffMap[group] ?? band.start,
    alpStart: alp.start,
    alpEnd:   alp.end,
    saving: false,
  }
  window.addEventListener('mousedown', onWindowMouseDownActivity, true)
  window.addEventListener('keydown', onActivityKeydown)
}

function closeActivityPopover() {
  activityPopover.value = null
  window.removeEventListener('mousedown', onWindowMouseDownActivity, true)
  window.removeEventListener('keydown', onActivityKeydown)
}

function onWindowMouseDownActivity(e) {
  if (activityEl.value && activityEl.value.contains(e.target)) return
  closeActivityPopover()
}

function onActivityKeydown(e) {
  if (e.key === 'Escape') closeActivityPopover()
}

async function saveActivityPopover() {
  const p = activityPopover.value
  if (!p) return
  p.saving = true
  try {
    if (!p.fullWed) {
      const cutoffMap = { ...(props.bellScheduleSettings?.WEDNESDAY_ACTIVITY_START ?? {}) }
      cutoffMap[p.group] = p.cutoff
      await axios.post(route('faculty-loading.bell-schedule.setting.update'), {
        setting_key: 'WEDNESDAY_ACTIVITY_START',
        value: cutoffMap,
        academic_term_id: filters.term_id,
      })
    }

    const alpByGrade = { ...(props.bellScheduleSettings?.WEDNESDAY_ALP_BY_GRADE ?? {}) }
    alpByGrade[p.grade] = { start: p.alpStart, end: p.alpEnd }
    await axios.post(route('faculty-loading.bell-schedule.setting.update'), {
      setting_key: 'WEDNESDAY_ALP_BY_GRADE',
      value: alpByGrade,
      academic_term_id: filters.term_id,
    })

    closeActivityPopover()
    await router.reload({ only: ['dayConfigsByGrade', 'bellScheduleSettings'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', err.response?.data?.message ?? 'Please review the values.', 'error')
  } finally {
    if (activityPopover.value) activityPopover.value.saving = false
  }
}

// ── Per-section, per-day Lunch popover ────────────────────────────────────────
// Deliberately separate from the grade-wide band editor above: this writes to
// ONE section's own lunch_start_{day}/lunch_end_{day}, never the shared
// timetable — mirrors Section::LUNCH_OVERRIDE_COLUMNS on the backend.
const LUNCH_OVERRIDE_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

const sectionLunchPopover = ref(null)
const sectionLunchEl = ref(null)

function openSectionLunchPopover(e, sectionId, band, day) {
  if (blockedSaving.value) return
  const suffix = LUNCH_OVERRIDE_SUFFIX_BY_DAY[day]
  const section = props.sections.find(s => s.id === sectionId)
  const grade = groupHeaderInfo(sectionId).grade_level
  const gradeDefault = props.dayConfigsByGrade?.[grade]?.[day]?.blocked?.find(b => b.type === 'LUNCH')
  const sectionOverride = (section?.[`lunch_start_${suffix}`] && section?.[`lunch_end_${suffix}`])
    ? { start: section[`lunch_start_${suffix}`].slice(0, 5), end: section[`lunch_end_${suffix}`].slice(0, 5) }
    : null
  const gradeOverride = props.lunchByGrade?.[grade]?.[day] ?? null
  const campusOverride = props.lunchCampus?.[day] ?? null
  const scope = sectionOverride ? 'section' : gradeOverride ? 'grade' : campusOverride ? 'campus' : 'section'
  const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

  const W = 300, H = 260
  sectionLunchPopover.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    sectionId,
    grade,
    day,
    sectionName: groupHeaderInfo(sectionId).section_name,
    scope, sectionOverride, gradeOverride, campusOverride,
    hasOverride: !!current,
    start: current?.start ?? band.start,
    end: current?.end ?? band.end,
    gradeDefaultLabel: gradeDefault ? `${gradeDefault.start}–${gradeDefault.end}` : null,
    defaultWindow: { start: band.start, end: band.end },
    saving: false,
  }
  window.addEventListener('mousedown', onWindowMouseDownSectionLunch, true)
  window.addEventListener('keydown', onSectionLunchKeydown)
}

function closeSectionLunchPopover() {
  sectionLunchPopover.value = null
  window.removeEventListener('mousedown', onWindowMouseDownSectionLunch, true)
  window.removeEventListener('keydown', onSectionLunchKeydown)
}

function onWindowMouseDownSectionLunch(e) {
  if (sectionLunchEl.value && sectionLunchEl.value.contains(e.target)) return
  closeSectionLunchPopover()
}

function onSectionLunchKeydown(e) {
  if (e.key === 'Escape') closeSectionLunchPopover()
}

function onLunchScopeChange(scope) {
  const p = sectionLunchPopover.value
  if (!p) return
  const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
  p.start = current?.start ?? p.defaultWindow.start
  p.end = current?.end ?? p.defaultWindow.end
  p.hasOverride = !!current
}

async function saveSectionLunchPopover(clear = false) {
  const p = sectionLunchPopover.value
  if (!p) return
  const suffix = LUNCH_OVERRIDE_SUFFIX_BY_DAY[p.day]
  p.saving = true
  try {
    if (p.scope === 'section') {
      await axios.patch(route('faculty-loading.sections.lunch', { section: p.sectionId, day: p.day }), {
        [`lunch_start_${suffix}`]: clear ? '' : p.start,
        [`lunch_end_${suffix}`]: clear ? '' : p.end,
        academic_term_id: filters.term_id,
      })
    } else {
      const routeName = p.scope === 'grade' ? 'faculty-loading.bell-schedule.break.grade' : 'faculty-loading.bell-schedule.break.campus'
      const params = p.scope === 'grade'
        ? { type: 'lunch', grade: p.grade, day: p.day }
        : { type: 'lunch', day: p.day }
      await axios.patch(route(routeName, params), {
        start: clear ? null : p.start, end: clear ? null : p.end, academic_term_id: filters.term_id,
      })
    }
    closeSectionLunchPopover()
    await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'lunchByGrade', 'lunchCampus'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', scheduleBlockError(err), 'error')
  } finally {
    if (sectionLunchPopover.value) sectionLunchPopover.value.saving = false
  }
}

// ── Per-section, per-day Recess popover ───────────────────────────────────────
// Mirrors the Lunch popover above: writes to ONE section's own
// recess_start_{day}/recess_end_{day}, never the shared timetable — see
// Section::RECESS_OVERRIDE_COLUMNS on the backend.
const RECESS_OVERRIDE_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

const sectionRecessPopover = ref(null)
const sectionRecessEl = ref(null)

function openSectionRecessPopover(e, sectionId, band, day) {
  if (blockedSaving.value) return
  const suffix = RECESS_OVERRIDE_SUFFIX_BY_DAY[day]
  const section = props.sections.find(s => s.id === sectionId)
  const grade = groupHeaderInfo(sectionId).grade_level
  const gradeDefault = props.dayConfigsByGrade?.[grade]?.[day]?.blocked?.find(b => b.type === 'RECESS')
  const sectionOverride = (section?.[`recess_start_${suffix}`] && section?.[`recess_end_${suffix}`])
    ? { start: section[`recess_start_${suffix}`].slice(0, 5), end: section[`recess_end_${suffix}`].slice(0, 5) }
    : null
  const gradeOverride = props.recessByGrade?.[grade]?.[day] ?? null
  const campusOverride = props.recessCampus?.[day] ?? null
  const scope = sectionOverride ? 'section' : gradeOverride ? 'grade' : campusOverride ? 'campus' : 'section'
  const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

  const W = 300, H = 260
  sectionRecessPopover.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    sectionId,
    grade,
    day,
    sectionName: groupHeaderInfo(sectionId).section_name,
    scope, sectionOverride, gradeOverride, campusOverride,
    hasOverride: !!current,
    start: current?.start ?? band.start,
    end: current?.end ?? band.end,
    gradeDefaultLabel: gradeDefault ? `${gradeDefault.start}–${gradeDefault.end}` : null,
    defaultWindow: { start: band.start, end: band.end },
    saving: false,
  }
  window.addEventListener('mousedown', onWindowMouseDownSectionRecess, true)
  window.addEventListener('keydown', onSectionRecessKeydown)
}

function closeSectionRecessPopover() {
  sectionRecessPopover.value = null
  window.removeEventListener('mousedown', onWindowMouseDownSectionRecess, true)
  window.removeEventListener('keydown', onSectionRecessKeydown)
}

function onWindowMouseDownSectionRecess(e) {
  if (sectionRecessEl.value && sectionRecessEl.value.contains(e.target)) return
  closeSectionRecessPopover()
}

function onSectionRecessKeydown(e) {
  if (e.key === 'Escape') closeSectionRecessPopover()
}

function onRecessScopeChange(scope) {
  const p = sectionRecessPopover.value
  if (!p) return
  const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
  p.start = current?.start ?? p.defaultWindow.start
  p.end = current?.end ?? p.defaultWindow.end
  p.hasOverride = !!current
}

async function saveSectionRecessPopover(clear = false) {
  const p = sectionRecessPopover.value
  if (!p) return
  const suffix = RECESS_OVERRIDE_SUFFIX_BY_DAY[p.day]
  p.saving = true
  try {
    if (p.scope === 'section') {
      await axios.patch(route('faculty-loading.sections.recess', { section: p.sectionId, day: p.day }), {
        [`recess_start_${suffix}`]: clear ? '' : p.start,
        [`recess_end_${suffix}`]: clear ? '' : p.end,
        academic_term_id: filters.term_id,
      })
    } else {
      const routeName = p.scope === 'grade' ? 'faculty-loading.bell-schedule.break.grade' : 'faculty-loading.bell-schedule.break.campus'
      const params = p.scope === 'grade'
        ? { type: 'recess', grade: p.grade, day: p.day }
        : { type: 'recess', day: p.day }
      await axios.patch(route(routeName, params), {
        start: clear ? null : p.start, end: clear ? null : p.end, academic_term_id: filters.term_id,
      })
    }
    closeSectionRecessPopover()
    await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'recessByGrade', 'recessCampus'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', scheduleBlockError(err), 'error')
  } finally {
    if (sectionRecessPopover.value) sectionRecessPopover.value.saving = false
  }
}

// ── White Space popover ───────────────────────────────────────────────────────
// A free/flexible block with NO grade default — unlike Lunch/Recess, it may
// not exist at all yet, so this also opens from a "+" button on the day
// header (band === null), not just from clicking an existing band. Three
// scopes, narrowest wins: this section only (Section::WHITE_SPACE_OVERRIDE_COLUMNS),
// this grade (WHITE_SPACE_BY_GRADE), or campus-wide (WHITE_SPACE_CAMPUS) — see
// SchedulingConstants::getWhiteSpaceWindow() on the backend.
const WHITE_SPACE_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

const whiteSpacePopover = ref(null)
const whiteSpaceEl = ref(null)

const whiteSpaceHasCurrentOverride = computed(() => {
  const p = whiteSpacePopover.value
  if (!p) return false
  const current = p.scope === 'section' ? p.sectionOverride : p.scope === 'grade' ? p.gradeOverride : p.campusOverride
  return !!current
})

function openWhiteSpacePopover(e, groupId, band, day) {
  if (blockedSaving.value) return
  const isSectionView = viewBy.value === 'section'
  const grade = singleGradeFor(groupId)
  if (grade === null || grade === undefined) return
  const sectionId = isSectionView ? groupId : null
  const suffix = WHITE_SPACE_SUFFIX_BY_DAY[day]
  const section = sectionId ? props.sections.find(s => s.id === sectionId) : null

  const sectionOverride = (section?.[`white_space_start_${suffix}`] && section?.[`white_space_end_${suffix}`])
    ? { start: section[`white_space_start_${suffix}`].slice(0, 5), end: section[`white_space_end_${suffix}`].slice(0, 5) }
    : null
  const gradeOverride = props.whiteSpaceByGrade?.[grade]?.[day] ?? null
  const campusOverride = props.whiteSpaceCampus?.[day] ?? null

  let scope
  if (isSectionView && sectionOverride) scope = 'section'
  else if (gradeOverride) scope = 'grade'
  else if (campusOverride) scope = 'campus'
  else scope = isSectionView ? 'section' : 'grade'

  const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

  const W = 320, H = 320
  whiteSpacePopover.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    groupId, sectionId, grade, day,
    isSectionView,
    sectionName: isSectionView ? groupHeaderInfo(groupId).section_name : null,
    scope,
    start: current?.start ?? (band?.start ?? ''),
    end:   current?.end   ?? (band?.end   ?? ''),
    sectionOverride, gradeOverride, campusOverride,
    saving: false,
  }
  window.addEventListener('mousedown', onWindowMouseDownWhiteSpace, true)
  window.addEventListener('keydown', onWhiteSpaceKeydown)
}

function closeWhiteSpacePopover() {
  whiteSpacePopover.value = null
  window.removeEventListener('mousedown', onWindowMouseDownWhiteSpace, true)
  window.removeEventListener('keydown', onWhiteSpaceKeydown)
}

function onWindowMouseDownWhiteSpace(e) {
  if (whiteSpaceEl.value && whiteSpaceEl.value.contains(e.target)) return
  closeWhiteSpacePopover()
}

function onWhiteSpaceKeydown(e) {
  if (e.key === 'Escape') closeWhiteSpacePopover()
}

/** Switching scope shows whatever is already set at THAT scope, not the
 *  previously-selected scope's values. */
function onWhiteSpaceScopeChange(scope) {
  const p = whiteSpacePopover.value
  if (!p) return
  const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
  p.start = current?.start ?? ''
  p.end   = current?.end   ?? ''
}

async function saveWhiteSpacePopover(clear = false) {
  const p = whiteSpacePopover.value
  if (!p) return
  p.saving = true
  try {
    if (p.scope === 'section') {
      const suffix = WHITE_SPACE_SUFFIX_BY_DAY[p.day]
      await axios.patch(route('faculty-loading.sections.white-space', { section: p.sectionId, day: p.day }), {
        [`white_space_start_${suffix}`]: clear ? '' : p.start,
        [`white_space_end_${suffix}`]:   clear ? '' : p.end,
        academic_term_id: filters.term_id,
      })
    } else if (p.scope === 'grade') {
      await axios.patch(route('faculty-loading.bell-schedule.white-space.grade', { grade: p.grade, day: p.day }), {
        start: clear ? null : p.start,
        end:   clear ? null : p.end,
        academic_term_id: filters.term_id,
      })
    } else {
      await axios.patch(route('faculty-loading.bell-schedule.white-space.campus', { day: p.day }), {
        start: clear ? null : p.start,
        end:   clear ? null : p.end,
        academic_term_id: filters.term_id,
      })
    }
    closeWhiteSpacePopover()
    await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'whiteSpaceByGrade', 'whiteSpaceCampus'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', scheduleBlockError(err), 'error')
  } finally {
    if (whiteSpacePopover.value) whiteSpacePopover.value.saving = false
  }
}

// ── Wellness popover ───────────────────────────────────────────────────────────
// Mirrors the White Space popover (same three scopes and merge-one-day-at-a-
// time endpoints). A full-Wednesday grade does not inherit the campus default,
// but this editor can deliberately add a section- or grade-scoped block.
const WELLNESS_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

const wellnessPopover = ref(null)
const wellnessEl = ref(null)

const wellnessHasCurrentOverride = computed(() => {
  const p = wellnessPopover.value
  if (!p) return false
  const current = p.scope === 'section' ? p.sectionOverride : p.scope === 'grade' ? p.gradeOverride : p.campusOverride
  return !!current
})

function openWellnessPopover(e, groupId, band, day) {
  if (blockedSaving.value) return
  const isSectionView = viewBy.value === 'section'
  const grade = singleGradeFor(groupId)
  if (grade === null || grade === undefined) return

  const sectionId = isSectionView ? groupId : null
  const suffix = WELLNESS_SUFFIX_BY_DAY[day]
  const section = sectionId ? props.sections.find(s => s.id === sectionId) : null

  const sectionOverride = (section?.[`wellness_start_${suffix}`] && section?.[`wellness_end_${suffix}`])
    ? { start: section[`wellness_start_${suffix}`].slice(0, 5), end: section[`wellness_end_${suffix}`].slice(0, 5) }
    : null
  const gradeOverride = props.wellnessByGrade?.[grade]?.[day] ?? null
  const campusOverride = props.wellnessCampus?.[day] ?? null
  const isFullWednesday = day === 'Wednesday' && props.wednesdayFullGrades.includes(grade)

  let scope
  if (isSectionView && sectionOverride) scope = 'section'
  else if (gradeOverride) scope = 'grade'
  else if (isFullWednesday) scope = isSectionView ? 'section' : 'grade'
  else if (campusOverride) scope = 'campus'
  else scope = isSectionView ? 'section' : 'grade'

  const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

  const W = 320, H = 320
  wellnessPopover.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    groupId, sectionId, grade, day,
    isSectionView, isFullWednesday,
    sectionName: isSectionView ? groupHeaderInfo(groupId).section_name : null,
    scope,
    start: current?.start ?? (band?.start ?? ''),
    end:   current?.end   ?? (band?.end   ?? ''),
    sectionOverride, gradeOverride, campusOverride,
    saving: false,
  }
  window.addEventListener('mousedown', onWindowMouseDownWellness, true)
  window.addEventListener('keydown', onWellnessKeydown)
}

function closeWellnessPopover() {
  wellnessPopover.value = null
  window.removeEventListener('mousedown', onWindowMouseDownWellness, true)
  window.removeEventListener('keydown', onWellnessKeydown)
}

function onWindowMouseDownWellness(e) {
  if (wellnessEl.value && wellnessEl.value.contains(e.target)) return
  closeWellnessPopover()
}

function onWellnessKeydown(e) {
  if (e.key === 'Escape') closeWellnessPopover()
}

function onWellnessScopeChange(scope) {
  const p = wellnessPopover.value
  if (!p) return
  const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
  p.start = current?.start ?? ''
  p.end   = current?.end   ?? ''
}

async function saveWellnessPopover(clear = false) {
  const p = wellnessPopover.value
  if (!p) return
  p.saving = true
  try {
    if (p.scope === 'section') {
      const suffix = WELLNESS_SUFFIX_BY_DAY[p.day]
      await axios.patch(route('faculty-loading.sections.wellness', { section: p.sectionId, day: p.day }), {
        [`wellness_start_${suffix}`]: clear ? '' : p.start,
        [`wellness_end_${suffix}`]:   clear ? '' : p.end,
        academic_term_id: filters.term_id,
      })
    } else if (p.scope === 'grade') {
      await axios.patch(route('faculty-loading.bell-schedule.wellness.grade', { grade: p.grade, day: p.day }), {
        start: clear ? null : p.start,
        end:   clear ? null : p.end,
        academic_term_id: filters.term_id,
      })
    } else {
      await axios.patch(route('faculty-loading.bell-schedule.wellness.campus', { day: p.day }), {
        start: clear ? null : p.start,
        end:   clear ? null : p.end,
        academic_term_id: filters.term_id,
      })
    }
    closeWellnessPopover()
    await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'wellnessByGrade', 'wellnessCampus'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', scheduleBlockError(err), 'error')
  } finally {
    if (wellnessPopover.value) wellnessPopover.value.saving = false
  }
}

// ── Consultation / Home Bound popover ─────────────────────────────────────────
// Grade+day scoped override, layered on top of the shared literal bell-
// schedule row instead of editing it directly — Tue/Wed/Thu/Fri all share ONE
// underlying TUEFRI_730_* row, so writing to that row directly (the original
// approach) changed all four days at once. The literal row (bellScheduleTimetables)
// is still read for two things: prefilling when no override exists yet, and
// checking whether a new start would overlap the previous class period (that
// period IS still shared across days, so it can't be silently shrunk per-day —
// see saveConsultationPopover). Mirrors SchedulingConstants::timetableKeyFor().
function timetableKeyFor(grade, day) {
  if (day === 'Monday') {
    if (grade === 7)  return 'MONDAY_G7G8'
    if (grade === 8)  return 'MONDAY_G8'
    if (grade === 9)  return 'MONDAY_G9'
    if (grade === 10) return 'MONDAY_G9G10'
    return 'MONDAY_G11G12'
  }
  if (grade <= 8)  return 'TUEFRI_730_G7G8'
  if (grade <= 10) return 'TUEFRI_730_G9G10'
  return 'TUEFRI_730_G11G12'
}

const consultationPopover = ref(null)
const consultationEl = ref(null)

const consultationHasOverride = computed(() => !!consultationPopover.value?.hasOverride)

function openConsultationPopover(e, groupId, day) {
  if (blockedSaving.value) return
  const grade = singleGradeFor(groupId)
  if (grade === null || grade === undefined) return

  const key = timetableKeyFor(grade, day)
  const rows = props.bellScheduleTimetables?.[key] ?? []
  const consultRow = rows.find(r => r.type === 'CONSULT')
  if (!consultRow) return

  const isSectionView = viewBy.value === 'section'
  const sectionId = isSectionView ? groupId : null
  const sectionOverride = sectionId ? props.consultationBySection?.[sectionId]?.[day] ?? null : null
  const gradeOverride = props.consultationByGrade?.[grade]?.[day] ?? null
  const campusOverride = props.consultationCampus?.[day] ?? null
  const scope = sectionOverride ? 'section' : gradeOverride ? 'grade' : campusOverride ? 'campus' : (isSectionView ? 'section' : 'grade')
  const override = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

  const W = 300, H = 260
  consultationPopover.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    grade, day, key, groupId, sectionId, isSectionView,
    sectionName: isSectionView ? groupHeaderInfo(groupId).section_name : null,
    scope, sectionOverride, gradeOverride, campusOverride,
    hasOverride: !!override,
    start: override?.start ?? consultRow.start,
    end: override?.end ?? consultRow.end,
    saving: false,
  }
  window.addEventListener('mousedown', onWindowMouseDownConsultation, true)
  window.addEventListener('keydown', onConsultationKeydown)
}

function onConsultationScopeChange(scope) {
  const p = consultationPopover.value
  if (!p) return
  const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
  const rows = props.bellScheduleTimetables?.[p.key] ?? []
  const fallback = rows.find(r => r.type === 'CONSULT')
  p.start = current?.start ?? fallback?.start ?? ''
  p.end = current?.end ?? fallback?.end ?? ''
  p.hasOverride = !!current
}

function closeConsultationPopover() {
  consultationPopover.value = null
  window.removeEventListener('mousedown', onWindowMouseDownConsultation, true)
  window.removeEventListener('keydown', onConsultationKeydown)
}

function onWindowMouseDownConsultation(e) {
  if (consultationEl.value && consultationEl.value.contains(e.target)) return
  closeConsultationPopover()
}

function onConsultationKeydown(e) {
  if (e.key === 'Escape') closeConsultationPopover()
}

async function saveConsultationPopover(clear = false) {
  const p = consultationPopover.value
  if (!p) return

  const confirmed = await Swal.fire({
    title: clear ? 'Reset Consultation to the shared schedule?' : 'Set Consultation?',
    html: clear
      ? `<b>${p.day}</b> for <b>Grade ${p.grade}</b> will go back to following the shared bell schedule.`
      : `Scope: <b>${p.scope === 'section' ? p.sectionName : p.scope === 'grade' ? `every Grade ${p.grade} section` : 'every section campus-wide'}</b>. `
        + `The save is allowed only when the affected calendars have no plotted schedule in this time.<br><br>New time: <b>${p.start}–${p.end}</b>`,
    icon: 'warning', showCancelButton: true, confirmButtonText: clear ? 'Reset' : 'Save',
  })
  if (!confirmed.isConfirmed) return

  p.saving = true
  try {
    const routeName = p.scope === 'section'
      ? 'faculty-loading.bell-schedule.consultation.section'
      : p.scope === 'grade'
        ? 'faculty-loading.bell-schedule.consultation.grade'
        : 'faculty-loading.bell-schedule.consultation.campus'
    const params = p.scope === 'section'
      ? { section: p.sectionId, day: p.day }
      : p.scope === 'grade' ? { grade: p.grade, day: p.day } : { day: p.day }
    await axios.patch(route(routeName, params), {
      start: clear ? null : p.start,
      end:   clear ? null : p.end,
      academic_term_id: filters.term_id,
    })
    closeConsultationPopover()
    await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'consultationBySection', 'consultationByGrade', 'consultationCampus'], preserveScroll: true })
    Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Could not save', scheduleBlockError(err), 'error')
  } finally {
    if (consultationPopover.value) consultationPopover.value.saving = false
  }
}

// ── Drag and drop ────────────────────────────────────────────────────────────

const DRAG_SNAP_MIN = 5

/** dragPayload: { kind: 'move', schedule, groupId } | { kind: 'place', load } */
const dragPayload = ref(null)
/** Live drop preview for the column currently under the pointer */
const dropTarget  = ref(null)
const dragBusy     = ref(false)
/** Stack of pre-move positions for drag moves in this session — most recent last. */
const MAX_UNDO_HISTORY = 10
const moveHistory = ref([])

function canDrag(s) {
  return !scheduleLocked.value && !isOverviewMode.value && s.status !== 'cancelled' && !!s.can_edit
    && !isSectionScopeLocked(s.section_id ?? s.section?.id)
}

/** Blocks the modal for rows the user can't touch (e.g. faculty viewing own classes). */
function onEventClick(s) {
  if (scheduleLocked.value || !s.can_edit || isSectionScopeLocked(s.section_id ?? s.section?.id)) return
  openForm(s)
}

function schoolYearIdForTerm(termId) {
  // filters.term_id can be a string when it comes straight from the URL query
  // string (Request::only() doesn't cast it), while terms[].id is numeric —
  // compare loosely so the lookup doesn't silently miss.
  return props.terms.find(t => String(t.id) === String(termId))?.school_year_id ?? null
}

function minutesFromPointerY(clientY, rect) {
  const y = clientY - rect.top
  let min = CAL_START + Math.round(y / SCALE)
  min = Math.round(min / DRAG_SNAP_MIN) * DRAG_SNAP_MIN
  return Math.max(CAL_START, Math.min(CAL_END, min))
}

function minToTime(min) {
  const h = Math.floor(min / 60)
  const m = min % 60
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`
}

function durationOf(s) {
  return timeToMin(s.end_time) - timeToMin(s.start_time)
}

function timesOverlapLocal(aStart, aEnd, bStart, bEnd) {
  return timeToMin(aStart) < timeToMin(bEnd) && timeToMin(aEnd) > timeToMin(bStart)
}

function isTbaName(name) {
  return !!name && name.startsWith('TBA')
}

/**
 * Instant client-side overlap pre-check against the schedules already on the
 * page — mirrors ConflictDetectionService's three axes (faculty/room/section)
 * for live highlighting while dragging. The authoritative check still happens
 * server-side via /schedules/validate before anything is committed.
 */
function findLiveConflicts({ facultyId, facultyName, classroomId, sectionId, day, startTime, endTime, excludeId }) {
  let faculty = null, room = null, section = null
  for (const s of (schedulesByDay.value[day] ?? [])) {
    if (s.id === excludeId || s.status === 'cancelled') continue
    if (!timesOverlapLocal(startTime, endTime, s.start_time, s.end_time)) continue

    if (!faculty && facultyId && s.faculty?.id === facultyId && !isTbaName(facultyName)) faculty = s
    if (!room && classroomId && s.classroom?.id === classroomId) room = s
    if (!section && sectionId && s.section_id === sectionId) section = s
  }
  return { faculty, room, section }
}

function dropTargetsEqual(a, b) {
  if (!a || !b) return a === b
  return a.groupId === b.groupId && a.day === b.day && a.startMin === b.startMin
    && a.endMin === b.endMin && a.hasConflict === b.hasConflict && a.message === b.message
}

function onDragStartEvent(e, s) {
  if (!canDrag(s)) { e.preventDefault(); return }
  dragPayload.value = { kind: 'move', schedule: s }
  e.dataTransfer.effectAllowed = 'move'
  e.dataTransfer.setData('text/plain', 'schedule:' + s.id)
}

function onDragStartLoad(e, load) {
  if (load.is_locked) { e.preventDefault(); return }
  dragPayload.value = { kind: 'place', load }
  e.dataTransfer.effectAllowed = 'copy'
  e.dataTransfer.setData('text/plain', 'load:' + load.load_assignment_id)
}

// rAF-throttled drag-over processing: native `dragover` can fire dozens of
// times per second, so the actual conflict-check work only runs once per
// animation frame, using whatever the latest pointer position was.
let dragFrame = null
let pendingDragOver = null
// Column geometry never moves during a drag — cache each column's rect for
// the duration of the drag instead of forcing a layout read on every event.
const columnRectCache = new Map()

function onDragEnd() {
  dragPayload.value = null
  dropTarget.value  = null
  pendingDragOver = null
  if (dragFrame) {
    cancelAnimationFrame(dragFrame)
    dragFrame = null
  }
  columnRectCache.clear()
  // A finished chip drag must not also open the suggestions popover.
  chipClickSuppressed = true
  setTimeout(() => { chipClickSuppressed = false }, 0)
}

function onDragOverColumn(e, groupId, day) {
  if (isOverviewMode.value) return
  if (!dragPayload.value) return
  pendingDragOver = { clientY: e.clientY, columnEl: e.currentTarget, groupId, day }
  if (dragFrame) return
  dragFrame = requestAnimationFrame(processPendingDragOver)
}

function processPendingDragOver() {
  dragFrame = null
  const pending = pendingDragOver
  pendingDragOver = null
  if (!pending || !dragPayload.value) return
  const { clientY, columnEl, groupId, day } = pending

  let rect = columnRectCache.get(columnEl)
  if (!rect) {
    rect = columnEl.getBoundingClientRect()
    columnRectCache.set(columnEl, rect)
  }

  const startMin = minutesFromPointerY(clientY, rect)
  const isMove   = dragPayload.value.kind === 'move'
  const item     = isMove ? dragPayload.value.schedule : dragPayload.value.load
  const duration = isMove ? durationOf(item) : sessionMinutesFor(item.next_session_type)
  const endMin   = Math.min(CAL_END, startMin + duration)
  const startTime = minToTime(startMin)
  const endTime   = minToTime(endMin)

  const conflicts = findLiveConflicts({
    facultyId:   item.faculty?.id ?? null,
    facultyName: item.faculty?.name,
    classroomId: isMove ? (item.classroom?.id ?? null) : null,
    sectionId:   item.section_id,
    day,
    startTime,
    endTime,
    excludeId: isMove ? item.id : null,
  })
  const hit   = conflicts.faculty || conflicts.section || conflicts.room
  const label = conflicts.faculty ? `Faculty busy: ${conflicts.faculty.subject?.code ?? ''}`
    : conflicts.section ? `Section busy: ${conflicts.section.subject?.code ?? ''}`
    : conflicts.room ? `Room busy: ${conflicts.room.subject?.code ?? ''}`
    : null

  const candidate = { groupId, day, startMin, endMin, hasConflict: !!hit, message: label }
  if (!dropTargetsEqual(candidate, dropTarget.value)) {
    dropTarget.value = candidate
  }
}

async function onDropColumn(e, groupId, day) {
  if (isOverviewMode.value || cardIsScopeLocked(groupId)) return
  const payload = dragPayload.value
  const target  = dropTarget.value
  dragPayload.value = null
  dropTarget.value  = null
  if (!payload || !target) return

  const startTime = minToTime(target.startMin)
  const endTime   = minToTime(target.endMin)

  if (payload.kind === 'move') {
    await commitMove(payload.schedule, day, startTime, endTime)
  } else {
    openPlaceForm(payload.load, day, startTime, endTime)
  }
}

async function commitMove(schedule, day, startTime, endTime, { recordHistory = true } = {}) {
  if (dragBusy.value) return
  if (schedule.day_of_week === day
      && schedule.start_time?.slice(0, 5) === startTime
      && schedule.end_time?.slice(0, 5) === endTime) {
    return
  }

  const prevPosition = {
    id:        schedule.id,
    day:       schedule.day_of_week,
    startTime: schedule.start_time?.slice(0, 5),
    endTime:   schedule.end_time?.slice(0, 5),
  }

  dragBusy.value = true
  try {
    const { data: result } = await axios.post(route('faculty-loading.schedules.validate'), {
      entry_type:       schedule.entry_type ?? 'class',
      faculty_id:       schedule.faculty?.id   ?? 0,
      subject_id:       schedule.subject?.id   ?? 0,
      section_id:       schedule.section_id,
      classroom_id:     schedule.classroom?.id ?? 0,
      academic_term_id: filters.term_id,
      day_of_week:      day,
      start_time:       startTime,
      end_time:         endTime,
      exclude_id:       schedule.id,
    })

    if (result.errors?.length) {
      await Swal.fire({
        icon: 'error',
        title: 'Cannot move schedule',
        html: `<ul class="text-left text-sm">${result.errors.map(m => `<li>• ${m}</li>`).join('')}</ul>`,
      })
      return
    }
    if (result.warnings?.length) {
      const confirmed = await Swal.fire({
        icon: 'warning',
        title: 'Move with warnings?',
        html: `<ul class="text-left text-sm">${result.warnings.map(m => `<li>• ${m}</li>`).join('')}</ul>`,
        showCancelButton: true,
        confirmButtonText: 'Move anyway',
      })
      if (!confirmed.isConfirmed) return
    }

    // Inertia's router.put() (not a raw axios.put) — Laravel's back() redirect
    // after a PUT must be auto-upgraded to 303 by Inertia's own middleware
    // (it only does this for requests carrying the X-Inertia header), otherwise
    // browsers re-issue the redirect as PUT against a GET-only route and 405.
    await new Promise((resolve, reject) => {
      router.put(route('faculty-loading.schedules.update', schedule.id), {
        title:            schedule.title ?? '',
        category:         schedule.category ?? '',
        faculty_id:       schedule.faculty?.id   ?? null,
        subject_id:       schedule.subject?.id   ?? null,
        section_id:       schedule.section_id,
        classroom_id:     schedule.classroom?.id ?? null,
        school_year_id:   schedule.school_year_id,
        academic_term_id: filters.term_id,
        day_of_week:      day,
        start_time:       startTime,
        end_time:         endTime,
        status:           schedule.status,
        remarks:          schedule.remarks ?? '',
        force:            true,
      }, {
        preserveScroll: true,
        onSuccess: () => resolve(),
        onError:   (errors) => reject(errors),
      })
    })

    if (recordHistory) {
      moveHistory.value.push(prevPosition)
      if (moveHistory.value.length > MAX_UNDO_HISTORY) moveHistory.value.shift()
    }
  } catch (errors) {
    const message = errors && typeof errors === 'object'
      ? Object.values(errors).flat().join('\n')
      : 'Failed to move schedule.'
    await Swal.fire('Error', message, 'error')
  } finally {
    dragBusy.value = false
  }
}

/** Steps back through moveHistory one entry at a time — each undo is itself a
 * normal validated move, so it can be blocked/warned if the old slot was
 * taken in the meantime, and does not push a new history entry. */
async function undoLastMove() {
  if (!moveHistory.value.length || dragBusy.value) return
  const entry = moveHistory.value[moveHistory.value.length - 1]
  const live = props.schedules.find(s => s.id === entry.id)
  if (!live) {
    moveHistory.value.pop()
    return
  }
  moveHistory.value.pop()
  await commitMove(live, entry.day, entry.startTime, entry.endTime, { recordHistory: false })
}

/** Ctrl+Z / Cmd+Z triggers undoLastMove — but never when the user is typing
 * in a field (native text-undo must keep working) or a modal/popover is open. */
function isEditableTarget(el) {
  if (!el) return false
  return el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || el.isContentEditable
}

function anyModalOpen() {
  return modal.value || swapRequestModal.value || swapReviewModal.value || versionsModal.value
    || saveVersionModal.value || removedModal.value || autoPlace.show
    || !!activityPopover.value || !!quickCreate.value || !!sectionLunchPopover.value || !!sectionRecessPopover.value
}

function onGlobalKeydown(e) {
  if (e.key !== 'z' || e.shiftKey || !(e.ctrlKey || e.metaKey)) return
  if (!(isManage.value || isUnit.value) || isReview.value) return
  if (isEditableTarget(document.activeElement) || anyModalOpen()) return
  if (!moveHistory.value.length || dragBusy.value) return
  e.preventDefault()
  undoLastMove()
}

onMounted(() => window.addEventListener('keydown', onGlobalKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onGlobalKeydown))

// ── Click/drag-to-create (Google Calendar-style) ─────────────────────────────
//
// Mousedown on an empty slot anchors a ghost event (15-min snap); dragging
// vertically stretches it; a plain click defaults to one hour. Releasing opens
// a quick-create popover (Save / More options), Esc or click-away cancels.

const CREATE_SNAP_MIN    = 15
const DEFAULT_CREATE_MIN = 60

const createDraft = ref(null) // { groupId, day, rect, anchorMin, startMin, endMin, moved, startClientY }
const quickCreate = ref(null) // { x, y, groupId, day, allowClass, sectionPinned, facultyPinned }
const qcEl        = ref(null)
const qcValidation = ref(null)
const qc = reactive({
  mode: 'class', // 'class' | 'block' (block = non-teaching / section activity)
  title: '', category: '',
  subject_id: null, faculty_id: null, section_id: null, classroom_id: null,
  start_time: '', end_time: '',
  saving: false,
})

// Swallows the column-mousedown that immediately follows a click-away close,
// so dismissing the popover doesn't instantly start a new ghost.
let suppressCreateOnce = false

function canQuickCreate(groupId) {
  if (scheduleLocked.value || isOverviewMode.value) return false
  if (isManage.value) return true
  // unit/self reach: own-calendar columns only (props.faculty is already
  // server-filtered to the reachable set). Section-wide adds are manage-only.
  return viewBy.value === 'faculty' && props.faculty.some(f => String(f.id) === String(groupId))
}

function snapMin(min) {
  return Math.round(min / CREATE_SNAP_MIN) * CREATE_SNAP_MIN
}

function columnMinAt(clientY, rect) {
  const raw = CAL_START + (clientY - rect.top) / SCALE
  return Math.max(CAL_START, Math.min(CAL_END, snapMin(raw)))
}

function onColumnMouseDown(e, groupId, day) {
  if (e.button !== 0 || suppressCreateOnce) return
  if (quickCreate.value) { closeQuickCreate(); return }
  if (dragPayload.value || dragBusy.value) return
  if (!canQuickCreate(groupId)) return
  if (e.target.closest('[data-evt]')) return // clicking an event edits it instead

  e.preventDefault() // no text selection while stretching the ghost
  const rect   = e.currentTarget.getBoundingClientRect()
  const anchor = Math.min(columnMinAt(e.clientY, rect), CAL_END - CREATE_SNAP_MIN)
  createDraft.value = {
    groupId, day, rect,
    anchorMin: anchor,
    startMin:  anchor,
    endMin:    anchor + CREATE_SNAP_MIN,
    moved: false,
    startClientY: e.clientY,
  }
  window.addEventListener('mousemove', onCreateDragMove)
  window.addEventListener('mouseup', onCreateDragEnd)
}

function onCreateDragMove(e) {
  const d = createDraft.value
  if (!d) return
  if (!d.moved && Math.abs(e.clientY - d.startClientY) > 6) d.moved = true
  if (!d.moved) return
  const cur = columnMinAt(e.clientY, d.rect)
  if (cur >= d.anchorMin) {
    d.startMin = d.anchorMin
    d.endMin   = Math.max(cur, d.anchorMin + CREATE_SNAP_MIN)
  } else {
    d.startMin = Math.min(cur, d.anchorMin - CREATE_SNAP_MIN)
    d.endMin   = d.anchorMin
  }
}

function onCreateDragEnd(e) {
  window.removeEventListener('mousemove', onCreateDragMove)
  window.removeEventListener('mouseup', onCreateDragEnd)
  const d = createDraft.value
  if (!d) return
  if (!d.moved) {
    // Plain click — default one hour, clamped to the calendar bottom.
    d.endMin   = Math.min(d.anchorMin + DEFAULT_CREATE_MIN, CAL_END)
    d.startMin = Math.min(d.anchorMin, d.endMin - CREATE_SNAP_MIN)
  }
  openQuickCreate(e, d)
}

function openQuickCreate(e, d) {
  const allowClass    = canManageClasses.value
  const sectionPinned = viewBy.value === 'section' ? Number(d.groupId) : null
  const facultyPinned = viewBy.value === 'faculty' && String(d.groupId) !== 'tba' ? Number(d.groupId) : null

  Object.assign(qc, {
    mode: allowClass ? 'class' : 'block',
    title: '', category: '',
    subject_id:   null,
    faculty_id:   facultyPinned,
    section_id:   sectionPinned,
    classroom_id: null,
    start_time:   minToTime(d.startMin),
    end_time:     minToTime(d.endMin),
    saving: false,
  })
  qcValidation.value = null

  const W = 344, H = 460
  quickCreate.value = {
    x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
    y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
    groupId: d.groupId, day: d.day,
    allowClass, sectionPinned, facultyPinned,
  }
  window.addEventListener('mousedown', onWindowMouseDownQc, true)
  window.addEventListener('keydown', onQcKeydown)
  nextTick(runQuickValidate)
}

const qcBlockLabel = computed(() =>
  viewBy.value === 'section' ? 'Section Activity' : 'Non-teaching')

function setQcMode(mode) {
  qc.mode = mode
  qc.faculty_id = mode === 'block' && viewBy.value === 'section'
    ? null // section-wide by default; assignable in the form below
    : (quickCreate.value?.facultyPinned ?? qc.faculty_id)
  runQuickValidate()
}

function closeQuickCreate() {
  quickCreate.value  = null
  createDraft.value  = null
  qcValidation.value = null
  clearTimeout(qcValidateTimer)
  window.removeEventListener('mousedown', onWindowMouseDownQc, true)
  window.removeEventListener('keydown', onQcKeydown)
}

function onWindowMouseDownQc(e) {
  if (qcEl.value && qcEl.value.contains(e.target)) return
  closeQuickCreate()
  suppressCreateOnce = true
  setTimeout(() => { suppressCreateOnce = false }, 0)
}

function onQcKeydown(e) {
  if (e.key === 'Escape') closeQuickCreate()
}

// Ghost tracks manual time edits in the popover.
watch(() => [qc.start_time, qc.end_time], () => {
  if (!quickCreate.value || !createDraft.value) return
  const s = qc.start_time ? timeToMin(qc.start_time) : null
  const en = qc.end_time  ? timeToMin(qc.end_time)  : null
  if (s !== null && en !== null && en > s) {
    createDraft.value.startMin = s
    createDraft.value.endMin   = en
  }
  runQuickValidate()
})

let qcValidateTimer = null
function runQuickValidate() {
  if (!quickCreate.value) return
  clearTimeout(qcValidateTimer)
  qcValidateTimer = setTimeout(async () => {
    if (!quickCreate.value || !filters.term_id || !qc.start_time || !qc.end_time) return
    const entryType = qc.mode === 'class' ? 'class' : 'non_teaching'
    if (entryType === 'class' && !qc.faculty_id) { qcValidation.value = null; return }
    if (entryType === 'non_teaching' && !qc.faculty_id && !qc.section_id) { qcValidation.value = null; return }
    try {
      const { data } = await axios.post(route('faculty-loading.schedules.validate'), {
        entry_type:       entryType,
        faculty_id:       qc.faculty_id,
        subject_id:       qc.subject_id   ?? 0,
        section_id:       qc.section_id   ?? 0,
        classroom_id:     qc.classroom_id ?? 0,
        academic_term_id: filters.term_id,
        day_of_week:      quickCreate.value.day,
        start_time:       qc.start_time,
        end_time:         qc.end_time,
        exclude_id:       null,
      })
      qcValidation.value = data
    } catch { /* validation display is best-effort; store() re-validates */ }
  }, 250)
}

const qcCanSave = computed(() => {
  if (!quickCreate.value || qc.saving) return false
  if (qcValidation.value?.errors?.length) return false
  if (!qc.start_time || !qc.end_time || qc.end_time <= qc.start_time) return false
  if (qc.mode === 'class') {
    return !!(qc.subject_id && qc.faculty_id && qc.section_id && qc.classroom_id)
  }
  return !!qc.title.trim() && !!(qc.faculty_id || qc.section_id)
})

function saveQuickCreate() {
  if (!qcCanSave.value) return
  qc.saving = true
  const base = {
    faculty_id:       qc.faculty_id,
    section_id:       qc.section_id,
    classroom_id:     qc.classroom_id,
    school_year_id:   schoolYearIdForTerm(filters.term_id),
    academic_term_id: filters.term_id,
    day_of_week:      quickCreate.value.day,
    start_time:       qc.start_time,
    end_time:         qc.end_time,
    status:           'active',
    remarks:          '',
  }
  const payload = qc.mode === 'class'
    ? { ...base, subject_id: qc.subject_id, force: true }
    : { ...base, entry_type: 'non_teaching', title: qc.title.trim(), category: qc.category || null }

  router.post(route('faculty-loading.schedules.store'), payload, {
    preserveScroll: true,
    onSuccess: () => closeQuickCreate(),
    onError:   (errors) => {
      qcValidation.value = { errors: Object.values(errors).flat(), warnings: [] }
    },
    onFinish: () => { qc.saving = false },
  })
}

/** Hand the popover state to the full modal for the long-form fields. */
function qcMoreOptions() {
  const d = quickCreate.value
  validationResult.value = null
  form.reset()
  Object.assign(form, {
    id: null,
    entry_type:         qc.mode === 'class' ? 'class' : 'non_teaching',
    title:              qc.title,
    category:           qc.category,
    load_assignment_id: null,
    faculty_id:         qc.faculty_id,
    subject_id:         qc.subject_id,
    section_id:         qc.section_id,
    classroom_id:       qc.classroom_id,
    school_year_id:     schoolYearIdForTerm(filters.term_id),
    academic_term_id:   filters.term_id,
    day_of_week:        d.day,
    start_time:         qc.start_time,
    end_time:           qc.end_time,
    status:             'active',
    remarks:            '',
    force:              false,
  })
  closeQuickCreate()
  modal.value = true
  checkConflicts()
}

function sectionLabel(id) {
  const s = props.sections.find(x => String(x.id) === String(id))
  return s ? `Grade ${s.levelid} — ${s.sectionname}` : `Section ${id}`
}

onBeforeUnmount(() => {
  window.removeEventListener('mousemove', onCreateDragMove)
  window.removeEventListener('mouseup', onCreateDragEnd)
  window.removeEventListener('mousedown', onWindowMouseDownQc, true)
  window.removeEventListener('keydown', onQcKeydown)
  window.removeEventListener('mousedown', onWindowMouseDownChip, true)
  window.removeEventListener('keydown', onChipKeydown)
  clearTimeout(qcValidateTimer)
})

/** Open the edit modal prefilled from an "unplaced subjects" tray chip —
 *  via drag-onto-a-slot or a picked suggestion (which also prefills the
 *  section's own classroom; store() requires one). End time is always
 *  derived from the subject's session_type — 30 min for its ILP session,
 *  50 min regular — never taken from the caller's `endTime` guess, so it
 *  can't drift from what the server will actually enforce on save. */
function openPlaceForm(load, day, startTime, endTime, classroomId = null, sessionType = null) {
  validationResult.value = null
  form.reset()
  const resolvedType = sessionType ?? load.next_session_type ?? 'regular'
  Object.assign(form, {
    id:                 null,
    load_assignment_id: load.load_assignment_id,
    faculty_id:         load.faculty?.id ?? null,
    subject_id:         load.subject?.id ?? null,
    section_id:         load.section_id,
    classroom_id:       classroomId,
    school_year_id:     schoolYearIdForTerm(filters.term_id),
    academic_term_id:   filters.term_id,
    day_of_week:        day,
    start_time:         startTime,
    end_time:           minToTime(timeToMin(startTime) + sessionMinutesFor(resolvedType)),
    session_type:       resolvedType,
    status:             'active',
    remarks:            '',
    force:              false,
  })
  modal.value = true
  checkConflicts()
}

// ── Auto-Place Remaining (bulk incremental placement) ────────────────────────

const autoPlace = reactive({
  show: false, loading: false, committing: false,
  proposals: [], failures: [], summary: null, commitErrors: [],
})

async function runAutoPlacePreview() {
  if (!filters.term_id || autoPlace.loading) return
  autoPlace.loading      = true
  autoPlace.commitErrors = []
  try {
    const { data } = await axios.post(route('faculty-loading.schedules.auto-place.preview'), {
      academic_term_id: Number(filters.term_id),
      section_id:       filters.section_id ? Number(filters.section_id) : null,
      faculty_id:       filters.faculty_id ? Number(filters.faculty_id) : null,
    })
    autoPlace.proposals = data.proposals ?? []
    autoPlace.failures  = data.failures ?? []
    autoPlace.summary   = data.summary ?? null
    autoPlace.show      = true
  } catch (err) {
    showError(err, { fallback: 'Failed to compute placements.' })
  } finally {
    autoPlace.loading = false
  }
}

async function confirmAutoPlace() {
  if (!autoPlace.proposals.length || autoPlace.committing) return
  autoPlace.committing   = true
  autoPlace.commitErrors = []
  try {
    const { data } = await axios.post(route('faculty-loading.schedules.auto-place.commit'), {
      academic_term_id: Number(filters.term_id),
      schedules:        autoPlace.proposals,
    })
    autoPlace.show = false
    Swal.fire({ icon: 'success', title: 'Placed', text: data.message, timer: 2200, showConfirmButton: false })
    router.reload({ only: ['schedules', 'unplacedLoads'], preserveScroll: true })
  } catch (err) {
    if (err.response?.status === 422) {
      autoPlace.commitErrors = err.response.data.conflicts ?? [err.response.data.message]
    } else {
      showError(err, { fallback: 'Failed to save placements.' })
    }
  } finally {
    autoPlace.committing = false
  }
}

// ── Per-chip suggested slots popover ─────────────────────────────────────────

const chipSuggest   = ref(null) // { x, y, load, loading, data }
const chipSuggestEl = ref(null)
// After a chip drag, browsers can still fire a synthetic click — swallow it.
let chipClickSuppressed = false

function openChipSuggestions(e, load) {
  if (isOverviewMode.value || !isManage.value) return
  if (chipClickSuppressed || dragPayload.value) return

  const rect = e.currentTarget.getBoundingClientRect()
  const W = 300, H = 320
  chipSuggest.value = {
    x: Math.min(Math.max(rect.left, 8), window.innerWidth - W - 8),
    y: Math.min(rect.bottom + 6, window.innerHeight - H - 8),
    load, loading: true, data: null,
  }
  window.addEventListener('mousedown', onWindowMouseDownChip, true)
  window.addEventListener('keydown', onChipKeydown)

  axios.post(route('faculty-loading.schedules.auto-place.suggestions'), {
    academic_term_id:   Number(filters.term_id),
    load_assignment_id: load.load_assignment_id,
  }).then(({ data }) => {
    if (chipSuggest.value?.load.load_assignment_id !== load.load_assignment_id) return
    chipSuggest.value.data    = data
    chipSuggest.value.loading = false
  }).catch(() => {
    if (chipSuggest.value?.load.load_assignment_id !== load.load_assignment_id) return
    chipSuggest.value.loading = false
  })
}

function closeChipSuggestions() {
  chipSuggest.value = null
  window.removeEventListener('mousedown', onWindowMouseDownChip, true)
  window.removeEventListener('keydown', onChipKeydown)
}

function onWindowMouseDownChip(e) {
  if (chipSuggestEl.value && chipSuggestEl.value.contains(e.target)) return
  closeChipSuggestions()
}

function onChipKeydown(e) {
  if (e.key === 'Escape') closeChipSuggestions()
}

/** Picking a suggested slot funnels into the existing prefilled save modal. */
function pickSuggestedSlot(slot) {
  const load        = chipSuggest.value.load
  const classroomId = chipSuggest.value.data?.classroom_id ?? null
  const sessionType = chipSuggest.value.data?.session_type ?? null
  closeChipSuggestions()
  openPlaceForm(load, slot.day_of_week, slot.start_time.slice(0, 5), slot.end_time.slice(0, 5), classroomId, sessionType)
}

// ── Reassign to another faculty (reuses load-balance transfer) ───────────────

const reassign = ref(null) // { load_assignment_id, label, from_id, from_name, to_user_id, saving }

/** Accepts either an auto-place failure entry or an unplaced-tray chip. */
function openReassign(item) {
  reassign.value = {
    load_assignment_id: item.load_assignment_id,
    label:     `${item.subject_code ?? item.subject?.code ?? 'Load'} · ${item.section_name ?? ''}`,
    from_id:   item.faculty_id ?? item.faculty?.id ?? null,
    from_name: item.faculty_name ?? item.faculty?.name ?? 'TBA',
    to_user_id: null,
    saving:    false,
  }
}

const reassignTargets = computed(() =>
  props.faculty.filter(f => String(f.id) !== String(reassign.value?.from_id)))

async function confirmReassign() {
  const r = reassign.value
  if (!r?.to_user_id || r.saving) return
  r.saving = true
  try {
    const { data } = await axios.post(route('faculty-loading.load-balance.apply'), {
      type:               'transfer',
      load_assignment_id: r.load_assignment_id,
      to_user_id:         r.to_user_id,
    })
    reassign.value = null
    Swal.fire({ icon: 'success', title: 'Reassigned', text: data.message ?? 'Load moved.', timer: 2200, showConfirmButton: false })
    router.reload({ only: ['schedules', 'unplacedLoads', 'faculty'], preserveScroll: true })
    // Stale proposals after a transfer — recompute if the preview is open.
    if (autoPlace.show) runAutoPlacePreview()
  } catch (err) {
    showError(err, { fallback: 'Reassign failed.' })
  } finally {
    if (reassign.value) reassign.value.saving = false
  }
}

// ── Formatters ───────────────────────────────────────────────────────────────

function fmtTime(t) {
  if (!t) return '—'
  const [h, m] = t.split(':')
  const hour = parseInt(h)
  return `${hour % 12 || 12}:${m} ${hour >= 12 ? 'PM' : 'AM'}`
}


// ── Form & modal ─────────────────────────────────────────────────────────────

const modal            = ref(false)
const validationResult = ref(null)
const realigning       = ref(false)

// "Day pattern:" is the stable prefix ScheduleValidationService uses for the
// day-pattern-divergence warning — matched here (not on the full message) so
// the realign button survives future wording tweaks to the message itself.
const patternWarning = computed(() =>
  (validationResult.value?.warnings ?? []).find((w) => w.startsWith('Day pattern:')) ?? null
)

const form = useForm({
  id: null, entry_type: 'class', title: '', category: '',
  load_assignment_id: null, faculty_id: null, subject_id: null, section_id: null, classroom_id: null,
  school_year_id: null, academic_term_id: null, day_of_week: '',
  start_time: '', end_time: '', session_type: null, status: 'active', remarks: '', force: false,
})

// School year is fully derivable from the term — the old visible dropdown was
// bound to term ids (a different id-space than school_years) and submitted
// wrong values when touched. Now auto-derived, no user-facing field.
watch(() => form.academic_term_id, (termId) => {
  form.school_year_id = schoolYearIdForTerm(termId)
})

// Canonical session length — mirrors SchedulingConstants::ILP_SESSION_MINUTES
// / REGULAR_SESSION_MINUTES. The server recomputes and enforces this on save
// regardless of what's submitted; this just keeps the modal's preview in sync.
function sessionMinutesFor(sessionType) {
  return sessionType === 'ilp' ? 30 : 50
}

// True only while placing a brand-new session against an unplaced load (not
// editing an existing row, not an ad-hoc non-teaching block) — that's the
// only case where duration is derived rather than freely typed.
const isNewPlacement = computed(() => !form.id && !!form.load_assignment_id && form.entry_type !== 'non_teaching')

watch(() => form.start_time, (v) => {
  if (isNewPlacement.value && v) {
    form.end_time = minToTime(timeToMin(v) + sessionMinutesFor(form.session_type))
  }
})

const modalTitle = computed(() => {
  const action = form.id ? 'Edit' : (form.entry_type === 'non_teaching' ? 'Add' : 'Assign')
  return `${action} ${form.entry_type === 'non_teaching' ? 'Non-teaching Block' : 'Schedule'}`
})

/**
 * Open the form modal.
 * - Pass a full schedule object (with s.id) to edit.
 * - Pass { section_id } to pre-fill a new-schedule form for that section.
 * - Pass nothing to open a blank new-schedule form.
 */
function openForm(s = null) {
  if (scheduleLocked.value) return
  const sectionId = s?.section_id ?? s?.section?.id
  if (sectionId && isSectionScopeLocked(sectionId)) return
  validationResult.value = null
  if (s && s.id) {
    Object.assign(form, {
      id:                 s.id,
      entry_type:         s.entry_type ?? 'class',
      title:              s.title ?? '',
      category:           s.category ?? '',
      load_assignment_id: s.load_assignment_id ?? null,
      faculty_id:         s.faculty?.id      ?? null,
      subject_id:         s.subject?.id      ?? null,
      section_id:         s.section_id,
      classroom_id:       s.classroom?.id    ?? null,
      school_year_id:     s.school_year_id ?? schoolYearIdForTerm(filters.term_id),
      academic_term_id:   filters.term_id    ?? null,
      day_of_week:        s.day_of_week,
      start_time:         s.start_time?.slice(0, 5) ?? '',
      end_time:           s.end_time?.slice(0, 5)   ?? '',
      status:             s.status,
      remarks:            s.remarks ?? '',
      force:              false,
    })
  } else {
    form.reset()
    form.id               = null
    form.entry_type       = 'class'
    form.status           = 'active'
    form.force            = false
    form.academic_term_id = filters.term_id    ?? null
    form.school_year_id   = schoolYearIdForTerm(filters.term_id)
    form.section_id       = s?.section_id ?? filters.section_id ?? null
  }
  modal.value = true
}

/** Blank form for a new non-teaching block. Self mode pins faculty to the user. */
function openNonTeachingForm() {
  if (scheduleLocked.value) return
  validationResult.value = null
  form.reset()
  form.id               = null
  form.entry_type       = 'non_teaching'
  form.status           = 'active'
  form.force            = false
  form.academic_term_id = filters.term_id ?? null
  form.school_year_id   = schoolYearIdForTerm(filters.term_id)
  form.faculty_id       = isSelf.value || props.faculty.length === 1
    ? (props.faculty[0]?.id ?? null)
    : (filters.faculty_id ?? null)
  form.section_id       = filters.section_id ?? null
  modal.value = true
}

function removeNonTeaching() {
  if (!form.id) return
  Swal.fire({
    icon: 'warning',
    title: 'Remove this block?',
    text: 'The non-teaching block will be removed from the calendar.',
    showCancelButton: true,
    confirmButtonText: 'Remove',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.delete(route('faculty-loading.schedules.destroy', form.id), {
      preserveScroll: true,
      onSuccess: () => { modal.value = false; validationResult.value = null },
    })
  })
}

function deletePermanently() {
  if (!form.id) return
  Swal.fire({
    icon: 'warning',
    title: 'Permanently delete this schedule?',
    text: 'This cannot be undone.',
    showCancelButton: true,
    confirmButtonText: 'Delete Permanently',
    confirmButtonColor: '#dc2626',
  }).then((res) => {
    if (!res.isConfirmed) return
    router.delete(route('faculty-loading.schedules.destroy', form.id), {
      preserveScroll: true,
      onSuccess: () => { modal.value = false; validationResult.value = null },
    })
  })
}

async function checkConflicts() {
  if (!form.academic_term_id || !form.day_of_week || !form.start_time || !form.end_time) return
  if (form.entry_type !== 'non_teaching' && !form.faculty_id) return
  if (form.entry_type === 'non_teaching' && !form.faculty_id && !form.section_id) return
  const payload = {
    entry_type:       form.entry_type,
    faculty_id:       form.faculty_id,
    subject_id:       form.subject_id   ?? 0,
    section_id:       form.section_id   ?? 0,
    classroom_id:     form.classroom_id ?? 0,
    academic_term_id: form.academic_term_id,
    day_of_week:      form.day_of_week,
    start_time:       form.start_time,
    end_time:         form.end_time,
    exclude_id:       form.id,
  }
  try {
    const { data } = await axios.post(route('faculty-loading.schedules.validate'), payload)
    validationResult.value = data
  } catch (e) {
    console.error(e)
  }
}

/** One-click fix for the "Day pattern:" warning — only available on an existing row. */
function realignToPattern() {
  if (!form.id || realigning.value) return
  realigning.value = true
  router.post(route('faculty-loading.schedules.realign', form.id), {}, {
    preserveScroll: true,
    onSuccess: () => { modal.value = false; validationResult.value = null },
    onFinish: () => { realigning.value = false },
  })
}

function save() {
  if (form.id) {
    form.put(route('faculty-loading.schedules.update', form.id), {
      onSuccess: () => { modal.value = false; validationResult.value = null },
    })
  } else {
    form.post(route('faculty-loading.schedules.store'), {
      onSuccess: () => { modal.value = false; validationResult.value = null },
    })
  }
}
</script>
