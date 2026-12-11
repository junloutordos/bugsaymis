<template>
  <Head title="My DTR" />
  <AdminLayout title="My DTR">
    <div class="space-y-6">

      <!-- Employee Header -->
      <AppCard>
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div class="flex items-center gap-3">
            <div class="h-10 w-10 rounded-full bg-indigo-100 flex items-center justify-center text-indigo-600 font-bold text-sm shrink-0">
              {{ initials(employee.name) }}
            </div>
            <div data-help="dtr-schedule">
              <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ employee.name }}</h1>
              <p class="text-sm text-slate-500">
                {{ employee.position || 'No position' }}
                <span v-if="employee.badge_id" class="ml-1 text-slate-400">· Badge {{ employee.badge_id }}</span>
              </p>
              <p v-if="activeScheduleName" class="text-xs text-indigo-500 mt-0.5">
                Schedule: <span class="font-medium">{{ activeScheduleName }}</span>
                <span v-if="activeScheduleTimes" class="ml-1 font-mono text-indigo-400">({{ activeScheduleTimes }})</span>
              </p>
              <p v-else class="text-xs text-amber-500 mt-0.5">⚠ No schedule assigned — late & undertime will not be computed</p>
            </div>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <AppIconButton label="Previous month" variant="secondary" @click="changeMonth(-1)">
              <ChevronLeftIcon class="h-4 w-4" />
            </AppIconButton>
            <input
              v-model="currentMonth"
              type="month"
              data-help="dtr-month"
              @change="goMonth"
              class="border border-slate-200 rounded-lg px-3 py-1.5 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-400"
            />
            <AppIconButton label="Next month" variant="secondary" @click="changeMonth(1)">
              <ChevronRightIcon class="h-4 w-4" />
            </AppIconButton>
            <AppButton v-if="isCos && isCurrentMonth && !props.advanceRecord" variant="warning" :disabled="advanceGenerating" @click="submitMyAdvanceGenerate"
              title="Generate your advance cut-off entry for tomorrow">
              <BoltIcon class="h-4 w-4" :class="{ 'animate-pulse': advanceGenerating }" />
              {{ advanceGenerating ? 'Generating…' : 'Generate Advance Entry' }}
            </AppButton>
            <div v-if="isCos" class="flex flex-wrap items-end gap-2 rounded-lg border border-amber-100 bg-amber-50 px-3 py-2">
              <div>
                <label class="block text-[11px] font-semibold uppercase tracking-wide text-amber-700">Checklist from</label>
                <input v-model="cosDateFrom" type="date"
                  class="mt-1 border border-amber-200 rounded-lg px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white"
                  title="Checklist date from" />
              </div>
              <div>
                <label class="block text-[11px] font-semibold uppercase tracking-wide text-amber-700">Checklist to</label>
                <input v-model="cosDateTo" type="date"
                  class="mt-1 border border-amber-200 rounded-lg px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 bg-white"
                  title="Checklist date to" />
              </div>
            </div>
            <AppButton v-if="canMonitor" as="a" :href="route('hr.dtr-submissions.index')" variant="secondary">
              Team DTR status
            </AppButton>
            <AppButton class="ml-1" data-help="dtr-print" @click="printChecklist">
              <PrinterIcon class="h-4 w-4" />Print Checklist
            </AppButton>
          </div>
        </div>
      </AppCard>

      <UnreturnedBanner :notice="unreturned" />

      <!-- Flash -->
      <div v-if="$page.props.flash?.success"
        class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <CheckCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.success }}
      </div>
      <div v-if="$page.props.flash?.error"
        class="bg-danger-50 border border-danger-100 text-danger-700 rounded-lg px-4 py-3 text-sm flex items-center gap-2">
        <ExclamationCircleIcon class="h-4 w-4 shrink-0" />{{ $page.props.flash.error }}
      </div>

      <!-- COS Advance Entry Banner -->
      <div v-if="isCos && props.advanceRecord"
           class="bg-sky-50 border border-sky-200 rounded-xl p-4 flex items-start gap-3 justify-between">
        <div class="flex items-start gap-3">
          <InformationCircleIcon class="h-5 w-5 text-sky-500 shrink-0 mt-0.5" />
          <div>
            <p class="text-sm font-semibold text-sky-800">
              Advance Entry — {{ toDateStr(props.advanceRecord.work_date) }}
            </p>
            <p v-if="advanceInCurrentMonth" class="text-xs text-sky-600 mt-0.5">
              This row is your cut-off date advance entry. Fill in your expected time directly in the highlighted row before your payroll cut-off.
            </p>
            <p v-else class="text-xs text-sky-600 mt-0.5">
              This advance entry falls in {{ advanceMonthLabel }} — switch month to fill in your expected time.
            </p>
          </div>
        </div>
        <button v-if="!advanceInCurrentMonth" @click="goToAdvanceMonth"
          class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 text-xs bg-sky-600 hover:bg-sky-700 text-white rounded-lg font-medium transition-colors">
          Go to {{ advanceMonthLabel }}
        </button>
      </div>

      <!-- DTR period submission -->
      <div v-if="submission" class="rounded-xl border p-4" :class="submissionTone.box" data-help="dtr-submission">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div class="min-w-0">
            <p class="text-sm font-semibold" :class="submissionTone.title">{{ submissionHeadline }}</p>
            <p class="mt-0.5 text-xs" :class="submissionTone.text">{{ submissionDetail }}</p>
          </div>

          <div v-if="submission.can_submit"
               class="flex flex-wrap items-end gap-2">
            <template v-if="submission.group === 'non_plantilla'">
              <div>
                <label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-500">From</label>
                <input type="date" :value="submission.period_from" disabled
                  class="mt-1 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1.5 text-sm text-slate-500" />
              </div>
              <div>
                <label class="block text-[11px] font-semibold uppercase tracking-wide text-slate-500">To</label>
                <input v-model="submitTo" type="date" :min="submission.period_from" :max="todayStr"
                  class="mt-1 rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              </div>
            </template>
            <AppButton variant="warning" class="shrink-0" :disabled="submitting || (submission.group === 'non_plantilla' && !submitTo)" @click="confirmSubmitPeriod">
              <LockClosedIcon class="h-4 w-4" /> Submit DTR
            </AppButton>
          </div>
        </div>
        <p v-if="!submission.can_submit && submission.reason && !['submitted', 'approved'].includes(submission.state)"
           class="mt-2 text-xs" :class="submissionTone.text">{{ submission.reason }}</p>
      </div>

      <!-- Printed DTR (Document Tracking) -->
      <div v-if="submission?.printed" class="rounded-xl border border-slate-200 bg-white p-4" data-help="dtr-printed">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-slate-800">Printed DTR: {{ fmtLong(submission.printed.period_from) }} – {{ fmtLong(submission.printed.period_to) }}</p>
            <p class="mt-0.5 text-xs text-slate-500">{{ printedStageLabel }}</p>
            <p v-if="submission.printed.received_at" class="mt-0.5 text-xs text-success-600">HR received your printed DTR on {{ fmtLong(submission.printed.received_at.slice(0, 10)) }}.</p>
          </div>
          <a v-if="submission.printed.document_url" :href="submission.printed.document_url"
             class="shrink-0 text-xs font-medium text-indigo-600 hover:text-indigo-800">
            {{ submission.printed.tracking_no }}: open in Document Tracking
          </a>
        </div>

        <div v-if="submission.printed.can_file" class="mt-4 grid gap-3 sm:grid-cols-2">
          <label class="text-xs font-medium text-slate-600">Signed DTR (PDF, JPG or PNG, up to 8 MB; 14 MB in all)
            <input type="file" accept="application/pdf,image/png,image/jpeg" class="mt-1 block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700" @change="pickScan" />
          </label>
          <label class="text-xs font-medium text-slate-600">Supporting files, optional (up to 5)
            <input type="file" multiple accept="application/pdf,image/png,image/jpeg" class="mt-1 block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-medium file:text-slate-700" @change="pickExtras" />
          </label>
          <p v-if="fileError" class="text-xs text-danger-600 sm:col-span-2" role="alert">{{ fileError }}</p>
          <div class="sm:col-span-2">
            <AppButton :disabled="!scanFile || filing" :loading="filing" @click="filePrinted">File printed DTR</AppButton>
          </div>
        </div>
      </div>

      <!-- Summary Stats -->
      <div class="grid grid-cols-3 sm:grid-cols-5 lg:grid-cols-9 gap-2" data-help="dtr-summary">
        <div class="bg-emerald-50 rounded-xl border border-emerald-100 p-3 text-center">
          <p class="text-[11px] text-emerald-600 font-semibold uppercase tracking-wide">Present</p>
          <p class="text-xl font-bold text-emerald-700 mt-0.5">{{ summary.present }}</p>
        </div>
        <div class="bg-red-50 rounded-xl border border-red-100 p-3 text-center">
          <p class="text-[11px] text-red-500 font-semibold uppercase tracking-wide">Absent</p>
          <p class="text-xl font-bold text-red-600 mt-0.5">{{ summary.absent }}</p>
        </div>
        <div class="bg-amber-50 rounded-xl border border-amber-100 p-3 text-center">
          <p class="text-[11px] text-amber-600 font-semibold uppercase tracking-wide">Half Day</p>
          <p class="text-xl font-bold text-amber-700 mt-0.5">{{ summary.half_day }}</p>
        </div>
        <div class="bg-blue-50 rounded-xl border border-blue-100 p-3 text-center">
          <p class="text-[11px] text-blue-600 font-semibold uppercase tracking-wide">On Leave</p>
          <p class="text-xl font-bold text-blue-700 mt-0.5">{{ summary.on_leave }}</p>
        </div>
        <div class="bg-violet-50 rounded-xl border border-violet-100 p-3 text-center">
          <p class="text-[11px] text-violet-600 font-semibold uppercase tracking-wide">Holiday</p>
          <p class="text-xl font-bold text-violet-700 mt-0.5">{{ summary.holiday }}</p>
        </div>
        <div class="bg-rose-50 rounded-xl border border-rose-100 p-3 text-center">
          <p class="text-[11px] text-rose-600 font-semibold uppercase tracking-wide">WFH</p>
          <p class="text-xl font-bold text-rose-700 mt-0.5">{{ summary.wfh ?? 0 }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-3 text-center">
          <p class="text-[11px] text-slate-500 font-semibold uppercase tracking-wide">Total Hrs</p>
          <p class="text-xl font-bold text-slate-800 mt-0.5">{{ summary.total_hours }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-3 text-center">
          <p class="text-[11px] text-amber-500 font-semibold uppercase tracking-wide">Late (m)</p>
          <p class="text-xl font-bold text-amber-600 mt-0.5">{{ summary.total_late }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-3 text-center">
          <p class="text-[11px] text-orange-500 font-semibold uppercase tracking-wide">Undertime</p>
          <p class="text-xl font-bold text-orange-600 mt-0.5">{{ summary.total_ut }}</p>
        </div>
        <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-3 text-center">
          <p class="text-[11px] text-emerald-500 font-semibold uppercase tracking-wide">Overtime</p>
          <p class="text-xl font-bold text-emerald-600 mt-0.5">{{ summary.total_ot }}</p>
        </div>
      </div>

      <!-- Calendar Grid -->
      <AppCard :padded="false" data-help="dtr-calendar">
       <div class="p-4">
        <h2 class="font-heading text-sm font-semibold text-slate-900 mb-3">{{ monthLabel }}</h2>
        <div class="grid grid-cols-7 mb-1">
          <div v-for="d in ['Sun','Mon','Tue','Wed','Thu','Fri','Sat']" :key="d"
               class="text-center text-[11px] font-semibold text-slate-400 py-1.5">{{ d }}</div>
        </div>
        <div class="grid grid-cols-7 gap-1">
          <div v-for="n in firstDayOfWeek" :key="'pad-'+n" class="min-h-[76px]"></div>
          <div
            v-for="cell in calendarCells"
            :key="cell.date"
            :class="['min-h-[76px] rounded-lg border p-1.5 text-xs relative flex flex-col', cellBg(cell)]"
          >
            <span :class="['text-[11px] font-bold leading-none mb-1', cell.isToday ? 'text-indigo-600' : 'text-slate-500']">
              {{ cell.day }}
              <span v-if="cell.isToday" class="ml-0.5 inline-block h-1.5 w-1.5 rounded-full bg-indigo-500 align-middle"></span>
            </span>
            <template v-if="cell.record">
              <div class="font-mono text-[11px] text-slate-500 leading-[1.4] space-y-px flex-1">
                <!-- AM In -->
                <div v-if="cell.record.time_in_am || cell.record.penned_time_in_am || cell.wfhIn" class="flex gap-1">
                  <span class="text-slate-400">in</span>
                  <span :class="timeColor(cell.record, 'time_in_am', cell.wfhIn)">
                    {{ fmtTime(cell.record.time_in_am || cell.record.penned_time_in_am || cell.wfhIn) }}
                  </span>
                </div>
                <!-- AM Out -->
                <div v-if="cell.record.time_out_am || cell.record.penned_time_out_am" class="flex gap-1">
                  <span class="text-slate-400">out</span>
                  <span :class="cell.record.time_out_am ? '' : 'text-red-500'">
                    {{ fmtTime(cell.record.time_out_am || cell.record.penned_time_out_am) }}
                  </span>
                </div>
                <!-- PM In -->
                <div v-if="cell.record.time_in_pm || cell.record.penned_time_in_pm" class="flex gap-1">
                  <span class="text-slate-400">in</span>
                  <span :class="cell.record.time_in_pm ? '' : 'text-red-500'">
                    {{ fmtTime(cell.record.time_in_pm || cell.record.penned_time_in_pm) }}
                  </span>
                </div>
                <!-- PM Out -->
                <div v-if="cell.record.time_out_pm || cell.record.penned_time_out_pm || cell.wfhOut" class="flex gap-1">
                  <span class="text-slate-400">out</span>
                  <span :class="timeColor(cell.record, 'time_out_pm', cell.wfhOut)">
                    {{ fmtTime(cell.record.time_out_pm || cell.record.penned_time_out_pm || cell.wfhOut) }}
                  </span>
                </div>
                <!-- Leave / Gate Pass label -->
                <div v-if="cellSpecialLabel(cell)" class="text-red-500 font-bold text-[11px]">
                  {{ cellSpecialLabel(cell) }}
                </div>
              </div>
              <div v-if="cell.schedIn || cell.schedOut"
                class="font-mono text-[11px] text-indigo-400 leading-tight border-t border-indigo-100 mt-0.5 pt-0.5 text-center">
                {{ fmtTime(cell.schedIn) }}{{ cell.schedIn && cell.schedOut ? '–' : '' }}{{ fmtTime(cell.schedOut) }}
              </div>
              <div :class="[statusBadge(cell.record.attendance_status), 'mt-1 text-center rounded text-[8px] font-bold py-0.5 px-1 uppercase tracking-wide']">
                {{ recordStatusLabel(cell.record) }}
              </div>
              <div v-if="cell.record.late_minutes > 0 || cell.record.undertime_minutes > 0"
                class="flex gap-0.5 mt-0.5 justify-center flex-wrap">
                <span v-if="cell.record.late_minutes > 0"
                  class="text-[7px] font-bold bg-amber-100 text-amber-700 rounded px-1 leading-tight">
                  L {{ fmtMinutes(cell.record.late_minutes) }}
                </span>
                <span v-if="cell.record.undertime_minutes > 0"
                  class="text-[7px] font-bold bg-orange-100 text-orange-700 rounded px-1 leading-tight">
                  UT {{ fmtMinutes(cell.record.undertime_minutes) }}
                </span>
              </div>
            </template>
            <!-- WFH-only cell (no DTR record but WFH data exists) -->
            <template v-else-if="wfhByDate[cell.date]">
              <div class="font-mono text-[11px] text-red-500 leading-[1.4] space-y-px flex-1">
                <div class="flex gap-1"><span class="text-slate-400">in</span><span>{{ fmtTime(wfhByDate[cell.date].time_in) }}</span></div>
                <div v-if="wfhByDate[cell.date].break_out" class="flex gap-1"><span class="text-slate-400">out</span><span>{{ fmtTime(wfhByDate[cell.date].break_out) }}</span></div>
                <div v-if="wfhByDate[cell.date].break_in" class="flex gap-1"><span class="text-slate-400">in</span><span>{{ fmtTime(wfhByDate[cell.date].break_in) }}</span></div>
                <div class="flex gap-1"><span class="text-slate-400">out</span><span>{{ fmtTime(wfhByDate[cell.date].time_out) }}</span></div>
              </div>
              <div class="mt-1 text-center rounded text-[11px] font-bold py-0.5 px-1 uppercase tracking-wide bg-indigo-100 text-indigo-700">WFH</div>
            </template>
            <template v-else-if="!cell.isWorkDay">
              <span class="text-[11px] text-slate-300 mt-auto text-center">rest</span>
            </template>
            <template v-else>
              <span class="text-[11px] font-bold text-red-300 mt-auto text-center uppercase tracking-wide">absent</span>
            </template>
          </div>
        </div>
       </div>
      </AppCard>

      <!-- Detail Table -->
      <AppCard :padded="false" data-help="dtr-detail">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
          <h2 class="font-heading text-sm font-semibold text-slate-900">Detail Records</h2>
          <p class="text-xs text-slate-400">Click "Pen entry" on any row to fill in missing time slots or mark official travel.</p>
        </div>
        <AppTable :card="false" :is-empty="!records.length" :skeleton-cols="15">
          <template #head>
              <tr>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Date</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Day</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">AM In</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">AM Out</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">PM In</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">PM Out</th>
                <th class="px-4 py-3 text-left text-xs font-semibold text-indigo-400 uppercase tracking-wide whitespace-nowrap">Sched. In</th>
                <th class="px-4 py-3 text-left text-xs font-semibold text-indigo-400 uppercase tracking-wide whitespace-nowrap">Sched. Lunch</th>
                <th class="px-4 py-3 text-left text-xs font-semibold text-indigo-400 uppercase tracking-wide whitespace-nowrap">Sched. Out</th>
                <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Hrs</th>
                <th class="px-4 py-3 text-right text-xs font-semibold text-amber-500 uppercase tracking-wide">Late</th>
                <th class="px-4 py-3 text-right text-xs font-semibold text-orange-500 uppercase tracking-wide">UT</th>
                <th class="px-4 py-3 text-right text-xs font-semibold text-emerald-500 uppercase tracking-wide">OT</th>
                <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
                <th class="px-4 py-3"></th>
              </tr>
          </template>

              <tr v-for="r in records" :key="r.id" :class="r.is_advance ? 'bg-amber-50/60 hover:bg-amber-50' : 'hover:bg-indigo-50/40'">
                <td class="px-4 py-3 text-slate-700 whitespace-nowrap text-xs">{{ toDateStr(r.work_date) }}</td>
                <td class="px-4 py-3 text-slate-500 text-xs font-medium">{{ getDayName(r.work_date) }}</td>
                <template v-if="r.is_advance">
                  <td v-for="pf in ['penned_time_in_am','penned_time_out_am','penned_time_in_pm','penned_time_out_pm']" :key="pf" class="px-2 py-1.5">
                    <input v-model="advancePennedForm[pf]" type="time"
                      class="w-[90px] border border-amber-200 rounded px-1.5 py-0.5 text-xs font-mono text-amber-700 focus:outline-none focus:ring-1 focus:ring-amber-400 bg-white" />
                    <p v-if="advancePennedForm.errors[pf]" class="mt-0.5 w-[90px] text-[10px] leading-tight text-red-600">{{ advancePennedForm.errors[pf] }}</p>
                  </td>
                </template>
                <template v-else>
                  <!-- AM In -->
                  <td class="px-4 py-3 font-mono text-xs whitespace-nowrap" :class="tableCellClass(r, 'time_in_am')">
                    {{ tableCellText(r, 'time_in_am') }}
                  </td>
                  <!-- AM Out -->
                  <td class="px-4 py-3 font-mono text-xs whitespace-nowrap" :class="tableCellClass(r, 'time_out_am')">
                    {{ tableCellText(r, 'time_out_am') }}
                  </td>
                  <!-- PM In -->
                  <td class="px-4 py-3 font-mono text-xs whitespace-nowrap" :class="tableCellClass(r, 'time_in_pm')">
                    {{ tableCellText(r, 'time_in_pm') }}
                  </td>
                  <!-- PM Out -->
                  <td class="px-4 py-3 font-mono text-xs whitespace-nowrap" :class="tableCellClass(r, 'time_out_pm')">
                    {{ tableCellText(r, 'time_out_pm') }}
                  </td>
                </template>
                <td class="px-4 py-3 font-mono text-xs whitespace-nowrap text-indigo-400">{{ fmtTime(r.scheduled_time_in) || '–' }}</td>
                <td class="px-4 py-3 font-mono text-xs whitespace-nowrap text-indigo-400">
                  <template v-if="r.scheduled_lunch_start && r.scheduled_lunch_end">{{ fmtTime(r.scheduled_lunch_start) }}–{{ fmtTime(r.scheduled_lunch_end) }}</template>
                  <template v-else>–</template>
                </td>
                <td class="px-4 py-3 font-mono text-xs whitespace-nowrap text-indigo-400">{{ fmtTime(r.scheduled_time_out) || '–' }}</td>
                <td class="px-4 py-3 text-right text-slate-700 text-xs tabular-nums">{{ r.hours_worked > 0 ? r.hours_worked : '—' }}</td>
                <td class="px-4 py-3 text-right text-xs tabular-nums" :class="r.late_minutes > 0 ? 'text-amber-600 font-semibold' : 'text-slate-300'">
                  <span v-if="!r.schedule_name" class="cursor-help text-slate-200" title="No schedule">n/a</span>
                  <span v-else>{{ fmtMinutes(r.late_minutes) }}</span>
                </td>
                <td class="px-4 py-3 text-right text-xs tabular-nums" :class="r.undertime_minutes > 0 ? 'text-orange-600 font-semibold' : 'text-slate-300'">
                  <span v-if="!r.schedule_name" class="cursor-help text-slate-200" title="No schedule">n/a</span>
                  <span v-else>{{ fmtMinutes(r.undertime_minutes) }}</span>
                </td>
                <td class="px-4 py-3 text-right text-xs tabular-nums" :class="r.overtime_minutes > 0 ? 'text-emerald-600 font-semibold' : 'text-slate-300'">
                  {{ fmtMinutes(r.overtime_minutes) }}
                </td>
                <td class="px-4 py-3">
                  <div class="flex items-center gap-1 flex-wrap">
                    <!-- Main status badge — hidden when a specific badge below replaces it -->
                    <AppBadge v-if="r.attendance_status !== 'on_leave' && !r.is_travel && !gatepassByDate[toDateStr(r.work_date)]"
                          :color="statusBadgeColor(r.attendance_status)">
                      {{ recordStatusLabel(r) }}
                    </AppBadge>
                    <span v-if="r.is_rest_day_work"
                      class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 text-indigo-700 whitespace-nowrap"
                      title="Worked on a rest day or holiday — basis for overtime, service credit or CTO">Rest-day work</span>
                    <!-- Gate pass badge (replaces main status badge) -->
                    <span v-if="gatepassByDate[toDateStr(r.work_date)]"
                          class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-red-100 text-red-600 whitespace-nowrap"
                          :title="gatepassTitle(toDateStr(r.work_date))">
                      {{ gatepassByDate[toDateStr(r.work_date)].label }}
                      <span v-if="gatepassByDate[toDateStr(r.work_date)].consumed_minutes > 0"
                            class="ml-1 font-normal opacity-80">
                        -{{ fmtMinutes(gatepassByDate[toDateStr(r.work_date)].consumed_minutes) }}
                      </span>
                    </span>
                    <!-- Half-day / time-range holiday, or a work suspension on a day the employee still reported -->
                    <span v-if="holidayChip(r)"
                          class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-violet-100 text-violet-700 whitespace-nowrap"
                          :title="holidayChipTitle(r)">
                      {{ holidayChip(r) }}
                    </span>
                    <!-- WFH badge — only when supplementary (status is not already 'wfh') -->
                    <span v-if="r.wfh_attendance_id && r.attendance_status !== 'wfh'"
                          class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-rose-100 text-rose-600 whitespace-nowrap"
                          title="Times sourced from WFH attendance log">WFH</span>
                    <!-- Leave type badge (replaces main status badge) -->
                    <span v-if="r.attendance_status === 'on_leave'"
                          class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-100 text-blue-700 whitespace-nowrap"
                          :title="leaveTitle(r)">
                      {{ r.leave_application?.leave_type?.code || 'L' }}
                    </span>
                    <!-- Travel badge (replaces main status badge) -->
                    <span v-if="r.is_travel"
                          class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-sky-100 text-sky-600 whitespace-nowrap"
                          :title="r.penned_remarks || 'On official travel'">T</span>
                    <!-- Advance entry badge -->
                    <span v-if="r.is_advance"
                          class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-700 whitespace-nowrap"
                          title="Advance entry — cut-off date, pending biometric confirmation">Advance</span>
                  </div>
                </td>
                <td class="px-4 py-3">
                  <template v-if="r.is_advance">
                    <button @click="saveAdvancePenned(r)" :disabled="advancePennedForm.processing"
                      class="text-xs bg-amber-500 hover:bg-amber-600 text-white px-2.5 py-1 rounded font-medium disabled:opacity-50 whitespace-nowrap">
                      {{ advancePennedForm.processing ? '…' : 'Save' }}
                    </button>
                  </template>
                  <template v-else>
                    <div class="flex items-center gap-2 whitespace-nowrap">
                      <!-- Penned-submitted lock (employee submitted) -->
                      <LockClosedIcon v-if="r.penned_submitted_at" class="h-4 w-4 text-amber-400" title="Penned entries submitted — contact HR to unlock" />
                      <!-- HR lock -->
                      <LockClosedIcon v-else-if="r.is_locked" class="h-4 w-4 text-red-300" title="Record locked by HR" />
                      <!-- Pen entry button: always visible; greyed out when the row is locked -->
                      <button v-if="!penLockReason(r)"
                        type="button"
                        @click="openEdit(r)"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-100 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                        title="Submit penned entry">
                        <PencilSquareIcon class="h-4 w-4" />Pen entry
                      </button>
                      <span v-else
                        role="button" aria-disabled="true"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-medium text-slate-400 cursor-not-allowed select-none"
                        :title="penLockReason(r)">
                        <PencilSquareIcon class="h-4 w-4" />Pen entry
                      </span>
                    </div>
                  </template>
                </td>
              </tr>

          <template #mobileCard>
            <div v-for="r in records" :key="r.id" class="p-4 space-y-2" :class="r.is_advance ? 'bg-amber-50/60' : ''">
              <div class="flex items-start justify-between gap-2">
                <div>
                  <p class="text-sm font-medium text-slate-800">{{ toDateStr(r.work_date) }}</p>
                  <p class="text-xs text-slate-500">{{ getDayName(r.work_date) }}</p>
                </div>
                <div class="flex items-center gap-1 flex-wrap justify-end">
                  <AppBadge v-if="r.attendance_status !== 'on_leave' && !r.is_travel && !gatepassByDate[toDateStr(r.work_date)]"
                        :color="statusBadgeColor(r.attendance_status)">
                    {{ recordStatusLabel(r) }}
                  </AppBadge>
                  <span v-if="r.is_rest_day_work"
                      class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 text-indigo-700 whitespace-nowrap"
                      title="Worked on a rest day or holiday — basis for overtime, service credit or CTO">Rest-day work</span>
                    <span v-if="gatepassByDate[toDateStr(r.work_date)]"
                        class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-red-100 text-red-600 whitespace-nowrap">
                    {{ gatepassByDate[toDateStr(r.work_date)].label }}
                  </span>
                  <span v-if="r.attendance_status === 'on_leave'"
                        class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-blue-100 text-blue-700 whitespace-nowrap">
                    {{ r.leave_application?.leave_type?.code || 'L' }}
                  </span>
                  <span v-if="r.is_travel"
                        class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-sky-100 text-sky-600 whitespace-nowrap">T</span>
                  <span v-if="r.is_advance"
                        class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-700 whitespace-nowrap">Advance</span>
                </div>
              </div>
              <div v-if="r.is_advance" class="grid grid-cols-2 gap-x-3 gap-y-2">
                <label v-for="pf in advanceFields" :key="pf.key" class="block">
                  <span class="block text-[11px] font-medium text-amber-700 mb-0.5">{{ pf.label }}</span>
                  <input v-model="advancePennedForm[pf.key]" type="time"
                    class="w-full border border-amber-200 rounded-lg px-2 py-1.5 text-sm font-mono text-amber-700 focus:outline-none focus:ring-2 focus:ring-amber-400 bg-white" />
                  <span v-if="advancePennedForm.errors[pf.key]" class="mt-0.5 block text-[11px] leading-tight text-red-600">{{ advancePennedForm.errors[pf.key] }}</span>
                </label>
              </div>
              <div v-else class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs font-mono">
                <span>AM {{ tableCellText(r, 'time_in_am') }} – {{ tableCellText(r, 'time_out_am') }}</span>
                <span>PM {{ tableCellText(r, 'time_in_pm') }} – {{ tableCellText(r, 'time_out_pm') }}</span>
              </div>
              <div class="flex flex-wrap gap-3 text-xs text-slate-500">
                <span>Hrs: <strong class="text-slate-700">{{ r.hours_worked > 0 ? r.hours_worked : '—' }}</strong></span>
                <span>Late: {{ fmtMinutes(r.late_minutes) }}</span>
                <span>UT: {{ fmtMinutes(r.undertime_minutes) }}</span>
                <span>OT: {{ fmtMinutes(r.overtime_minutes) }}</span>
              </div>
              <div class="pt-1">
                <template v-if="r.is_advance">
                  <button @click="saveAdvancePenned(r)" :disabled="advancePennedForm.processing"
                    class="text-xs bg-amber-500 hover:bg-amber-600 text-white px-2.5 py-1 rounded font-medium disabled:opacity-50 whitespace-nowrap">
                    {{ advancePennedForm.processing ? '…' : 'Save' }}
                  </button>
                </template>
                <template v-else>
                  <div class="flex items-center gap-2">
                    <LockClosedIcon v-if="r.penned_submitted_at" class="h-4 w-4 text-amber-400" />
                    <LockClosedIcon v-else-if="r.is_locked" class="h-4 w-4 text-red-300" />
                    <button v-if="!penLockReason(r)" type="button" @click="openEdit(r)"
                      class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs font-medium text-indigo-700 hover:bg-indigo-100 transition-colors">
                      <PencilSquareIcon class="h-4 w-4" />Pen entry
                    </button>
                    <span v-else role="button" aria-disabled="true"
                      class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-medium text-slate-400 cursor-not-allowed select-none">
                      <PencilSquareIcon class="h-4 w-4" />Pen entry
                    </span>
                    <span v-if="penLockReason(r)" class="text-[11px] text-slate-400">{{ penLockReason(r) }}</span>
                  </div>
                </template>
              </div>
            </div>
          </template>

          <template #empty>
            <EmptyState title="No records for this month." />
          </template>
        </AppTable>
      </AppCard>

    </div>

    <!-- Penned Entry Modal -->
    <AppModal
      :show="editModal.open"
      size="sm"
      :title="editModal.record?.is_advance ? 'Submit Advance Entry' : 'Submit Penned Entry'"
      :subtitle="`${toDateStr(editModal.record?.work_date)} — ${getDayName(editModal.record?.work_date)}`"
      @close="editModal.open = false"
    >
          <p v-if="editModal.record?.is_advance" class="text-[11px] text-amber-600 mb-4 font-medium">
            This is an advance cut-off entry. Enter your <span class="font-semibold">expected</span> time for this date. It will be replaced by biometric data once the actual day passes.
          </p>
          <p v-else-if="editIsComplete" class="text-xs text-sky-700 bg-sky-50 border border-sky-100 rounded-lg px-3 py-2 mb-4">
            All punches for this day are already recorded. You only need a penned entry if you were on official travel.
          </p>
          <p v-else class="text-[11px] text-slate-400 mb-4">
            Biometric punches are read-only. Fill in the <span class="text-red-500 font-medium">empty slots</span> with your actual time.
            This will be reviewed by HR.
          </p>

          <p v-if="editModal.record?.scheduled_lunch_start && editModal.record?.scheduled_lunch_end" class="text-[11px] text-indigo-500 mb-3">
            Official lunch break: <span class="font-mono font-medium">{{ fmtTime(editModal.record.scheduled_lunch_start) }} – {{ fmtTime(editModal.record.scheduled_lunch_end) }}</span>
          </p>

          <!-- Travel toggle -->
          <div class="mb-4 p-3 rounded-lg border border-slate-100 bg-slate-50">
            <label class="flex items-center gap-2 cursor-pointer select-none">
              <input type="checkbox" v-model="editForm.is_travel"
                class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-400" />
              <span class="text-sm font-medium text-slate-700">On Official Travel</span>
            </label>
            <p class="text-[11px] text-slate-400 mt-1 ml-6">Check if you were on official travel this day. Time slots become optional.</p>
          </div>

          <!-- Partial study leave: only for employees HR tagged, on days inside their period -->
          <div v-if="editCanPartialStudy" class="mb-4 p-3 rounded-lg border border-indigo-100 bg-indigo-50/50">
            <label class="flex items-center gap-2 cursor-pointer select-none">
              <input type="checkbox" v-model="editForm.is_study_partial"
                class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-400" />
              <span class="text-sm font-medium text-slate-700">Partial Study Leave</span>
            </label>
            <p class="text-[11px] text-slate-500 mt-1 ml-6">Check if a missing log, late arrival or undertime today was because of your study. Enter your reason in Remarks. HR will review it.</p>
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div v-for="field in ['time_in_am','time_out_am','time_in_pm','time_out_pm']" :key="field">
              <label class="block text-xs font-medium mb-1"
                :class="editModal.record?.[field] ? 'text-slate-500' : (editExcused ? 'text-slate-400' : 'text-red-500')">
                {{ fieldLabel(field) }}
                <span v-if="editModal.record?.[field]" class="font-normal text-slate-400">(biometric)</span>
                <span v-else-if="editExcused" class="font-normal text-slate-400">(optional)</span>
                <span v-else class="font-normal text-red-400">(enter penned)</span>
              </label>
              <div v-if="editModal.record?.[field]"
                class="w-full border border-slate-100 bg-slate-50 rounded-lg px-3 py-2 text-sm font-mono text-slate-400 select-none">
                {{ fmtTime(editModal.record[field]) }}
              </div>
              <input v-else
                v-model="editForm['penned_' + field]"
                type="time"
                :class="editExcused
                  ? 'w-full border border-slate-200 rounded-lg px-3 py-2 text-sm font-mono text-slate-500 focus:outline-none focus:ring-2 focus:ring-sky-400'
                  : 'w-full border border-red-200 rounded-lg px-3 py-2 text-sm font-mono text-red-600 focus:outline-none focus:ring-2 focus:ring-red-400'" />
            </div>
            <div class="col-span-2">
              <label class="app-label">Remarks</label>
              <input v-model="editForm.penned_remarks" type="text" :placeholder="editForm.is_study_partial ? 'Reason for your partial study leave (required)…' : 'Reason for penned entry (e.g. biometric malfunction)…'"
                class="app-input focus:ring-red-400" />
            </div>
          </div>

      <template #footer>
        <AppButton variant="secondary" @click="editModal.open = false">Cancel</AppButton>
        <AppButton @click="submitEdit" :loading="editForm.processing" :disabled="(editIsComplete && !editExcused) || (editForm.is_study_partial && !editForm.penned_remarks)">
          {{ editForm.processing ? 'Submitting…' : 'Submit Penned Entry' }}
        </AppButton>
      </template>
    </AppModal>

  </AdminLayout>
</template>

<script setup>
import UnreturnedBanner from '@/Components/GatePass/UnreturnedBanner.vue'
import { ref, computed, reactive, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppTable from '@/Components/AppTable.vue'
import AppModal from '@/Components/AppModal.vue'
import EmptyState from '@/Components/EmptyState.vue'
import Swal from 'sweetalert2'
import axios from 'axios'
import {
  ChevronLeftIcon, ChevronRightIcon, PrinterIcon,
  PencilSquareIcon, LockClosedIcon, CheckCircleIcon, ExclamationCircleIcon,
  InformationCircleIcon, BoltIcon,
} from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { wsCellLabel, statusOverride, holidayChip, holidayChipTitle } from '@/Utils/HR/holidayDisplay.js'

const { showError } = useErrorHandler()

const props = defineProps({
  unreturned: { type: Object, default: null },
  employee:       Object,
  records:        Array,
  summary:        Object,
  month:          String,
  wfhByDate:      { type: Object, default: () => ({}) },
  gatepassByDate: { type: Object, default: () => ({}) },
  hasPenned:      { type: Boolean, default: false },
  allSubmitted:   { type: Boolean, default: false },
  advanceRecord:  { type: Object, default: null },
  submission:     { type: Object, default: null },
  canMonitor:     { type: Boolean, default: false },
  lockedRanges:   { type: Array, default: () => [] },
  studyLeave:     { type: Array, default: () => [] }, // [{type, from, to}] periods around this month
})

const currentMonth = ref(props.month)

const isCos = computed(() =>
  ['COS Teaching', 'COS Non Teaching'].includes(props.employee?.emp_category)
)

// ── COS checklist date range ───────────────────────────────────────────────
function monthStart(month) {
  return `${month}-01`
}

function monthEnd(month) {
  const [y, m] = month.split('-').map(Number)
  return `${y}-${String(m).padStart(2, '0')}-${String(new Date(y, m, 0).getDate()).padStart(2, '0')}`
}

function defaultChecklistDateTo(month) {
  const end = monthEnd(month)
  const advanceDate = toDateStr(props.advanceRecord?.work_date)
  return advanceDate && advanceDate > end ? advanceDate : end
}

const cosDateFrom = ref(monthStart(props.month))
const cosDateTo   = ref(defaultChecklistDateTo(props.month))

function cosChecklistUrl() {
  const base = route('hr.my-dtr.checklist')
  if (isCos.value) {
    const params = new URLSearchParams({
      date_from: cosDateFrom.value,
      date_to: cosDateTo.value,
    })
    return `${base}?${params.toString()}`
  }
  return `${base}?month=${currentMonth.value}`
}

async function printChecklist() {
  if (isCos.value) {
    if (!cosDateFrom.value || !cosDateTo.value) {
      await Swal.fire('Checklist period required', 'Please select both date from and date to before printing.', 'warning')
      return
    }
    if (cosDateFrom.value > cosDateTo.value) {
      await Swal.fire('Invalid checklist period', 'Date from must be earlier than or equal to date to.', 'warning')
      return
    }
  }

  window.open(cosChecklistUrl(), '_blank', 'noopener')
}

const advanceInCurrentMonth = computed(() =>
  !!props.advanceRecord && toDateStr(props.advanceRecord.work_date).slice(0, 7) === currentMonth.value
)

const advanceMonthLabel = computed(() => {
  if (!props.advanceRecord) return ''
  const [y, m] = toDateStr(props.advanceRecord.work_date).slice(0, 7).split('-').map(Number)
  return new Date(y, m - 1, 1).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
})

function goToAdvanceMonth() {
  if (!props.advanceRecord) return
  currentMonth.value = toDateStr(props.advanceRecord.work_date).slice(0, 7)
  goMonth()
}

const isCurrentMonth = computed(() => {
  const n = new Date()
  const curr = `${n.getFullYear()}-${String(n.getMonth()+1).padStart(2,'0')}`
  return currentMonth.value === curr
})

const advanceGenerating = ref(false)

function submitMyAdvanceGenerate() {
  advanceGenerating.value = true
  router.post(route('hr.my-dtr.generate-advance'), {}, {
    onFinish: () => { advanceGenerating.value = false },
  })
}

// ── Helpers ──────────────────────────────────────────────────────────────────

function toDateStr(val) {
  if (!val) return ''
  return String(val).slice(0, 10)
}

function initials(name) {
  return (name ?? '').split(' ').map(w => w[0]).slice(0, 2).join('').toUpperCase()
}

function fmtTime(t) {
  if (!t) return ''
  return String(t).slice(0, 5)
}

function fmtMinutes(m) {
  const n = Math.round(Number(m) || 0)
  if (n <= 0) return '—'
  const h = Math.floor(n / 60)
  const r = n % 60
  if (h > 0 && r > 0) return `${h}h ${r}m`
  if (h > 0)           return `${h}h`
  return `${r}m`
}

function getDayName(dateVal) {
  const d = toDateStr(dateVal)
  if (!d) return ''
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short' })
}

function hasMissingSlots(r) {
  return !r.time_in_am || !r.time_out_am || !r.time_in_pm || !r.time_out_pm
}

// Why the "Pen entry" button is unavailable for a row (empty string = available)
function penLockReason(r) {
  if (r.penned_submitted_at) return 'Submitted. Contact HR to unlock.'
  if (r.is_locked) return 'Locked by HR.'
  const d = toDateStr(r.work_date)
  if (props.lockedRanges.some(x => d >= x.from && d <= x.to)) return 'This period is locked. Ask HR to unlock it.'
  return ''
}

/**
 * Returns CSS class for a time cell in the detail table.
 * Priority: WFH-sourced (rose) > biometric (grey) > penned (red) > WFH fallback (red) > leave/gatepass (red) > empty (light)
 */
function tableCellClass(r, field) {
  if (r[field]) return r.wfh_attendance_id ? 'text-rose-600 font-medium' : 'text-slate-700'
  if (r['penned_' + field]) return 'text-red-600 font-semibold'
  const dateStr = toDateStr(r.work_date)
  const wfh = props.wfhByDate[dateStr]
  // WFH fallback covers all four slots when biometric slot is empty
  if (field === 'time_in_am'  && wfh?.time_in)   return 'text-rose-500 font-semibold'
  if (field === 'time_out_am' && wfh?.break_out)  return 'text-rose-500 font-semibold'
  if (field === 'time_in_pm'  && wfh?.break_in)   return 'text-rose-500 font-semibold'
  if (field === 'time_out_pm' && wfh?.time_out)   return 'text-rose-500 font-semibold'
  if (r.is_travel) return 'text-sky-600 font-bold'
  if (r.attendance_status !== 'on_leave' && wsCellLabel(r.holiday, field)) return 'text-violet-700 font-bold'
  if (r.attendance_status === 'on_leave') return 'text-red-600 font-bold'
  if (r.attendance_status === 'on_official_business') return 'text-red-600 font-bold'
  if (r.attendance_status === 'on_study_leave') return 'text-indigo-600 font-bold'
  if (props.gatepassByDate[dateStr]) return 'text-red-500 font-bold'
  return 'text-slate-200'
}

function tableCellText(r, field) {
  if (r[field] || r['penned_' + field]) return fmtTime(r[field] || r['penned_' + field])
  const dateStr = toDateStr(r.work_date)
  const wfh = props.wfhByDate[dateStr]
  if (field === 'time_in_am'  && wfh?.time_in)   return fmtTime(wfh.time_in)
  if (field === 'time_out_am' && wfh?.break_out)  return fmtTime(wfh.break_out)
  if (field === 'time_in_pm'  && wfh?.break_in)   return fmtTime(wfh.break_in)
  if (field === 'time_out_pm' && wfh?.time_out)   return fmtTime(wfh.time_out)
  if (r.is_travel) return 'T'
  const gp = props.gatepassByDate[dateStr]
  if (gp) return gp.label
  const s = r.attendance_status
  const ws = s === 'on_leave' ? null : wsCellLabel(r.holiday, field)
  if (ws) return ws
  if (s === 'on_leave')             return 'L'
  if (s === 'on_official_business') return 'OB'
  if (s === 'on_study_leave')       return 'SL'
  return '–'
}

/**
 * Calendar cell: WFH color helper for AM-in/PM-out slots.
 */
function timeColor(record, field, wfhFallback) {
  if (record[field]) return record.wfh_attendance_id ? 'text-rose-500' : '' // WFH-sourced = red, biometric = normal
  if (record['penned_' + field]) return 'text-red-500'
  if (wfhFallback) return 'text-red-500'
  return 'text-red-500'
}

/**
 * Returns the special label (L / OB / OT / UT) for a calendar cell.
 */
function cellSpecialLabel(cell) {
  const s  = cell.record?.attendance_status
  const gp = props.gatepassByDate[cell.date]
  if (gp) return gp.label
  if (cell.record?.is_travel) return 'T'
  if (s === 'on_leave') return 'L'
  if (s === 'on_official_business') return 'OB'
  if (s === 'on_study_leave') return 'SL'
  return null
}

// ── Month navigation ─────────────────────────────────────────────────────────

function goMonth() {
  router.get(route('hr.my-dtr.index'), { month: currentMonth.value }, { preserveState: false })
}

function changeMonth(delta) {
  const [y, m] = currentMonth.value.split('-').map(Number)
  const d = new Date(y, m - 1 + delta, 1)
  currentMonth.value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0')
  goMonth()
}

const monthLabel = computed(() => {
  const [y, m] = currentMonth.value.split('-')
  return new Date(+y, +m - 1, 1).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' })
})

const activeScheduleName = computed(() => {
  const rec = [...props.records].reverse().find(r => r.schedule_name)
  return rec?.schedule_name ?? null
})

const activeScheduleTimes = computed(() => {
  const rec = [...props.records].reverse().find(r => r.scheduled_time_in || r.scheduled_time_out)
  if (!rec) return null
  const i = fmtTime(rec.scheduled_time_in)
  const o = fmtTime(rec.scheduled_time_out)
  const l = rec.scheduled_lunch_start && rec.scheduled_lunch_end
    ? ` · Lunch ${fmtTime(rec.scheduled_lunch_start)} – ${fmtTime(rec.scheduled_lunch_end)}`
    : ''
  if (i && o) return `${i} – ${o}${l}`
  return i || o || null
})

// ── Calendar grid ─────────────────────────────────────────────────────────────

const firstDayOfWeek = computed(() => {
  const [y, m] = currentMonth.value.split('-').map(Number)
  return new Date(y, m - 1, 1).getDay()
})

const daysInMonth = computed(() => {
  const [y, m] = currentMonth.value.split('-').map(Number)
  return new Date(y, m, 0).getDate()
})

const recordMap = computed(() => {
  const map = {}
  props.records.forEach(r => { map[toDateStr(r.work_date)] = r })
  return map
})

const now = new Date()
const todayStr = `${now.getFullYear()}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}`

const calendarCells = computed(() => {
  const cells = []
  const [y, m] = currentMonth.value.split('-').map(Number)
  for (let d = 1; d <= daysInMonth.value; d++) {
    const dateStr = `${y}-${String(m).padStart(2,'0')}-${String(d).padStart(2,'0')}`
    const dow = new Date(y, m - 1, d).getDay()
    const rec = recordMap.value[dateStr] ?? null
    const wfh = props.wfhByDate[dateStr] ?? null
    cells.push({
      day:       d,
      date:      dateStr,
      record:    rec,
      isWorkDay: rec ? rec.day_type !== 'rest_day' : (dow >= 1 && dow <= 5),
      isToday:   dateStr === todayStr,
      schedIn:   rec?.scheduled_time_in  ?? null,
      schedOut:  rec?.scheduled_time_out ?? null,
      // WFH fallback only when biometric/penned slot is empty
      wfhIn:  (!rec?.time_in_am  && !rec?.penned_time_in_am  && wfh?.time_in)  ? wfh.time_in  : null,
      wfhOut: (!rec?.time_out_pm && !rec?.penned_time_out_pm && wfh?.time_out) ? wfh.time_out : null,
    })
  }
  return cells
})

function cellBg(cell) {
  if ((cell.wfhIn || cell.wfhOut) && !cell.record) return 'bg-rose-50/60 border-rose-100'
  if (!cell.record) {
    if (!cell.isWorkDay) return 'bg-slate-50 border-slate-100'
    return 'bg-red-50/30 border-red-100'
  }
  if (cell.record.is_advance) return 'bg-amber-50 border-amber-300'
  const s = cell.record.attendance_status
  if (s === 'present')    return 'bg-emerald-50/70 border-emerald-100'
  if (s === 'absent')     return 'bg-red-50 border-red-200'
  if (s === 'half_day')   return 'bg-amber-50 border-amber-200'
  if (s === 'on_leave')   return 'bg-blue-50 border-blue-100'
  if (s === 'holiday')    return 'bg-violet-50 border-violet-100'
  if (s === 'wfh')        return 'bg-rose-50/70 border-rose-100'
  return 'bg-white border-slate-100'
}

function statusBadge(status) {
  return {
    present:              'bg-emerald-100 text-emerald-700',
    absent:               'bg-red-100 text-red-600',
    half_day:             'bg-amber-100 text-amber-700',
    on_leave:             'bg-blue-100 text-blue-700',
    holiday:              'bg-violet-100 text-violet-700',
    on_official_business: 'bg-cyan-100 text-cyan-700',
    on_study_leave:       'bg-indigo-100 text-indigo-700',
    wfh:                  'bg-rose-100 text-rose-700',
  }[status] ?? 'bg-slate-100 text-slate-600'
}

// A whole-day work suspension reads "Work Suspension" instead of "Holiday"
function recordStatusLabel(rec) {
  return statusOverride(rec) ?? statusLabel(rec.attendance_status)
}

function statusLabel(status) {
  return {
    present:              'Present',
    absent:               'Absent',
    half_day:             'Half Day',
    on_leave:             'On Leave',
    holiday:              'Holiday',
    on_official_business: 'OB',
    on_study_leave:       'Study Leave',
    wfh:                  'WFH',
  }[status] ?? (status ?? '').replace(/_/g, ' ')
}

// AppBadge color key for the detail-table main status pill (calendar cells keep using statusBadge() above)
function statusBadgeColor(status) {
  return {
    present:              'green',
    absent:               'red',
    half_day:             'amber',
    on_leave:             'blue',
    holiday:              'purple',
    on_official_business: 'orange',
    on_study_leave:       'indigo',
    wfh:                  'slate',
  }[status] ?? 'slate'
}

function fieldLabel(field) {
  return { time_in_am: 'AM In', time_out_am: 'AM Out', time_in_pm: 'PM In', time_out_pm: 'PM Out' }[field] ?? field
}

function gatepassTitle(dateStr) {
  const gp = props.gatepassByDate[dateStr]
  if (!gp) return ''
  let title = gp.type || gp.label
  if (gp.purpose) title += ` — ${gp.purpose}`
  if (gp.consumed_minutes > 0) title += ` (${fmtMinutes(gp.consumed_minutes)} deducted)`
  return title
}

function fmtDateRange(from, to) {
  const fmt = (d) => {
    if (!d) return ''
    const [y, m, day] = String(d).slice(0, 10).split('-').map(Number)
    return new Date(y, m - 1, day).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
  }
  if (!from) return ''
  return from === to ? fmt(from) : `${fmt(from)} – ${fmt(to)}`
}

function leaveTitle(r) {
  const type = r.leave_application?.leave_type?.name ?? 'Leave'
  const range = fmtDateRange(r.leave_application?.date_from, r.leave_application?.date_to)
  return range ? `${type} — ${range}` : type
}

// ── Submit Penned Entries ─────────────────────────────────────────────────────

const submitTo = ref(props.submission?.default_to ?? '')
const submitting = ref(false)
watch(() => props.submission, (s) => { submitTo.value = s?.default_to ?? '' })

const fmtLong = (d) => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : ''

const TONES = {
  red:   { box: 'bg-danger-50 border-danger-100', title: 'text-danger-700', text: 'text-danger-600' },
  amber: { box: 'bg-amber-50 border-amber-300', title: 'text-amber-800', text: 'text-amber-700' },
  green: { box: 'bg-success-50 border-success-100', title: 'text-success-700', text: 'text-success-600' },
  blue:  { box: 'bg-sky-50 border-sky-200', title: 'text-sky-800', text: 'text-sky-700' },
  slate: { box: 'bg-white border-slate-200', title: 'text-slate-800', text: 'text-slate-500' },
}

const submissionTone = computed(() => {
  const s = props.submission?.state
  if (s === 'locked' || s === 'overdue') return TONES.red
  if (s === 'returned' || s === 'due') return TONES.amber
  if (s === 'approved') return TONES.green
  if (s === 'submitted') return TONES.blue
  return TONES.slate
})

const submissionHeadline = computed(() => {
  const s = props.submission
  if (!s) return ''
  const label = `${fmtLong(s.period_from)} – ${fmtLong(s.period_to)}`
  switch (s.state) {
    case 'locked':    return `Locked: ${label}`
    case 'overdue':   return `DTR overdue by ${s.days_overdue} day(s): ${label}`
    case 'due':       return `DTR due ${fmtLong(s.due_date)}: ${label}`
    case 'returned':  return `HR returned your DTR for correction: ${label}`
    case 'submitted': return `Submitted: ${fmtLong(s.last_from)} – ${fmtLong(s.last_to)}`
    case 'approved':  return `Approved: ${fmtLong(s.last_from)} – ${fmtLong(s.last_to)}`
    default:          return `Next DTR: ${label}`
  }
})

const submissionDetail = computed(() => {
  const s = props.submission
  if (!s) return ''
  switch (s.state) {
    case 'locked':    return 'Your penned entries and submission are locked. Ask HR to unlock them.'
    case 'overdue':
    case 'due':       return s.group === 'non_plantilla'
                        ? 'Enter the last day of your cut-off, then submit. Your penned entries lock once you submit.'
                        : 'Review your penned entries, then submit. Your entries lock once you submit.'
    case 'returned':  return 'Make your corrections, then submit again.'
    case 'submitted': return 'Your entries are locked and waiting for HR approval.'
    case 'approved':  return 'HR has approved your penned entries for this period.'
    default:          return `Due ${fmtLong(s.due_date)}. You can submit once the period ends.`
  }
})

async function confirmSubmitPeriod() {
  const s = props.submission
  const to = s.group === 'plantilla' ? s.period_to : submitTo.value
  const result = await Swal.fire({
    title:             'Submit your DTR?',
    html:              `Period: <b>${fmtLong(s.period_from)} – ${fmtLong(to)}</b><br><br>I certify that these entries are true and correct. Your penned entries will be locked unless HR unlocks them.`,
    icon:              'warning',
    showCancelButton:  true,
    confirmButtonColor: '#d97706',
    confirmButtonText: 'Yes, submit',
    cancelButtonText:  'Cancel',
  })
  if (!result.isConfirmed) return

  submitting.value = true
  router.post(route('hr.my-dtr.submit-penned'), { date_from: s.period_from, date_to: to }, {
    preserveScroll: true,
    onFinish: () => { submitting.value = false },
  })
}

// ── Printed DTR filing (files travel as base64 JSON; multipart is blocked by Cloudflare) ──
const MAX_FILE_BYTES = 8 * 1024 * 1024
const MAX_TOTAL_BYTES = 14 * 1024 * 1024
const OK_TYPES = ['application/pdf', 'image/png', 'image/jpeg']
const scanFile = ref(null)
const extraFiles = ref([])
const filing = ref(false)
const fileError = ref('')

const PRINTED_STAGES = {
  not_filed:           'Not filed yet. Print and sign your DTR, then upload the signed copy here.',
  with_unit_head:      'With your Academic Unit Head for endorsement.',
  with_division_chief: 'With your Division Chief for approval.',
  with_ocd:            'With the Campus Director (OCD) for approval.',
  at_hr:               'With HR for payroll processing.',
  completed:           'Approved by everyone in the chain.',
  returned:            'Returned to you. Open it in Document Tracking to revise and resubmit.',
  rejected:            'Rejected. You can file a corrected printed DTR below.',
  in_transit:          'On its way through the approval chain.',
}
const printedStageLabel = computed(() => {
  const p = props.submission?.printed
  if (!p) return ''
  const base = PRINTED_STAGES[p.stage] ?? ''
  return p.holder && ['with_unit_head', 'with_division_chief', 'with_ocd', 'at_hr'].includes(p.stage) ? `${base} (${p.holder})` : base
})

function checkFile(f) {
  if (!OK_TYPES.includes(f.type)) return `${f.name}: only PDF, JPG or PNG files are accepted.`
  if (f.size > MAX_FILE_BYTES) return `${f.name}: each file must be 8 MB or smaller.`
  return ''
}
function pickScan(e) {
  const f = e.target.files?.[0] ?? null
  fileError.value = f ? checkFile(f) : ''
  if (!fileError.value && f && f.size + extraFiles.value.reduce((n, x) => n + x.size, 0) > MAX_TOTAL_BYTES) {
    fileError.value = 'Your files add up to more than 14 MB. Remove a supporting file or use smaller scans.'
  }
  scanFile.value = fileError.value ? null : f
  if (fileError.value) e.target.value = ''
}
function pickExtras(e) {
  const files = Array.from(e.target.files ?? [])
  const total = files.reduce((n, f) => n + f.size, scanFile.value?.size ?? 0)
  const bad = files.map(checkFile).find(Boolean) || (files.length > 5 ? 'You can attach at most 5 supporting files.' : '') ||
    (total > MAX_TOTAL_BYTES ? 'Your files add up to more than 14 MB. Remove a supporting file or use smaller scans.' : '')
  fileError.value = bad
  extraFiles.value = bad ? [] : files
  if (bad) e.target.value = ''
}
const readDataUri = (file) => new Promise((resolve, reject) => {
  const r = new FileReader()
  r.onload = () => resolve({ name: file.name, data_uri: r.result })
  r.onerror = () => reject(new Error(`Could not read ${file.name}.`))
  r.readAsDataURL(file)
})
async function filePrinted() {
  if (!scanFile.value || filing.value) return
  filing.value = true
  fileError.value = ''
  try {
    const scan = await readDataUri(scanFile.value)
    const extras = await Promise.all(extraFiles.value.map(readDataUri))
    router.post(route('hr.my-dtr.file-printed'), { submission_id: props.submission.printed.submission_id, scan, extras }, {
      preserveScroll: true,
      onSuccess: () => { scanFile.value = null; extraFiles.value = [] },
      onError: (errs) => { fileError.value = Object.values(errs)[0] ?? 'The printed DTR could not be filed.' },
      onFinish: () => { filing.value = false },
    })
  } catch (err) {
    fileError.value = err.message
    filing.value = false
  }
}

// ── Penned entry modal ────────────────────────────────────────────────────────

const editModal = reactive({ open: false, record: null })
// Every biometric slot already captured: the only thing left to declare is official travel
const editIsComplete = computed(() =>
  !!editModal.record && !editModal.record.is_advance && !hasMissingSlots(editModal.record)
)
const editForm  = useForm({
  penned_time_in_am: '', penned_time_out_am: '',
  penned_time_in_pm: '', penned_time_out_pm: '',
  penned_remarks: '',
  is_travel: false,
  is_study_partial: false,
})

// Partial Study Leave is offered only on days inside a Partial period HR tagged for this employee
const editCanPartialStudy = computed(() => {
  const d = toDateStr(editModal.record?.work_date)
  return !!d && props.studyLeave.some(p => p.type === 'partial' && d >= p.from && d <= p.to)
})
const editExcused = computed(() => editForm.is_travel || editForm.is_study_partial)
// Travel and partial study leave exclude each other
watch(() => editForm.is_travel, v => { if (v) editForm.is_study_partial = false })
watch(() => editForm.is_study_partial, v => { if (v) editForm.is_travel = false })

function openEdit(record) {
  editModal.record = record
  editModal.open   = true
  const p = (val) => fmtTime(val) || ''
  editForm.penned_time_in_am  = p(record.penned_time_in_am)
  editForm.penned_time_out_am = p(record.penned_time_out_am)
  editForm.penned_time_in_pm  = p(record.penned_time_in_pm)
  editForm.penned_time_out_pm = p(record.penned_time_out_pm)
  editForm.penned_remarks     = record.penned_remarks ?? ''
  editForm.is_travel = record.is_travel ?? false
  editForm.is_study_partial = record.is_study_partial ?? false
}

function submitEdit() {
  editForm.patch(route('hr.my-dtr.penned', editModal.record.id), {
    onSuccess: () => { editModal.open = false },
  })
}

// ── Inline advance penned entry ─────────────────────────────────────────────

const advancePennedForm = useForm({
  penned_time_in_am:  fmtTime(props.advanceRecord?.penned_time_in_am)  || '',
  penned_time_out_am: fmtTime(props.advanceRecord?.penned_time_out_am) || '',
  penned_time_in_pm:  fmtTime(props.advanceRecord?.penned_time_in_pm)  || '',
  penned_time_out_pm: fmtTime(props.advanceRecord?.penned_time_out_pm) || '',
  penned_remarks:     props.advanceRecord?.penned_remarks || '',
})

const advanceFields = [
  { key: 'penned_time_in_am',  label: 'AM In' },
  { key: 'penned_time_out_am', label: 'AM Out' },
  { key: 'penned_time_in_pm',  label: 'PM In' },
  { key: 'penned_time_out_pm', label: 'PM Out' },
]

function saveAdvancePenned(record) {
  advancePennedForm
    .transform(data => ({
      penned_time_in_am:  data.penned_time_in_am || null,
      penned_time_out_am: data.penned_time_out_am || null,
      penned_time_in_pm:  data.penned_time_in_pm || null,
      penned_time_out_pm: data.penned_time_out_pm || null,
      penned_remarks:     data.penned_remarks || null,
    }))
    .patch(route('hr.my-dtr.penned', record.id), { preserveScroll: true })
}
</script>
