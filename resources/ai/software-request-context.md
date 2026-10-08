# BugSayMis context pack (for software-request triage)

Philippine Science High School – Caraga Region Campus (PSHS-CRC) campus MIS: HR, payroll, faculty loading, performance (IPCR/PMS), recruitment, library, requests, SALN, document tracking, class records, WFH attendance, SIS/registrar, guidance/health, procurement, supply & property and more. Users: administrators, HR, division chiefs, faculty, staff, students, parents. Philippine rules apply (CSC leave rules, SSL salary grades, DOST/DepEd reporting).

## Backend Conventions

### Controllers
- Always return `Inertia::render('Path/To/Page', [...props])` — never blade views
- Thin controllers; heavy logic goes in Service classes under `app/Services/`
- Authorization: `$this->authorize('permission.string')` or middleware on route

### Permissions & Roles
```php
// Middleware — pipe = ANY, comma = ALL
->middleware('permission:hr.leave.view|hr.leave.approve')  // ANY
->middleware('permission:hr.leave.view,hr.employee.manage') // ALL

// In code
$user->hasPermission('hr.leave.view')
$user->hasAnyPermission(['hr.leave.view', 'hr.leave.approve'])
$user->hasAnyRole(['Administrator', 'AUH', 'CID Chief'])
$user->isSuperAdmin()   // Administrator role bypasses all permission checks
```
Permission string pattern: `module.submodule.action`

### Eloquent Patterns
```php
// Always eager load to avoid N+1
User::with(['role', 'division.divisionchief', 'office'])->get()

// Soft-delete = status column, no Laravel SoftDeletes trait
->where('status', '<>', 'inactive')

// Redirect after mutation
return back()->with('success', 'Record updated.');
return redirect()->route('resource.index')->with('success', 'Created.');
```

### Migrations
- Format: `YYYY_MM_DD_HHMMSS_description.php`
- Add columns with `->after('existing_column')`
- Always write a `down()` method
- Run in dev: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/<file>"`

### Migration discipline (blue-green) ⚠️
Migrations run as a **pre-deploy one-off task** (deploy.yml), **not** on container boot, and during a deploy the **old (blue) and new (green) code run side-by-side against the same RDS schema**. Therefore every migration must be **backward-compatible with the currently-deployed code**:
- **Additive changes are safe** — new nullable columns (`->after()`), new tables, new indexes. This covers ~95% of migrations; nothing changes for these.
- **Destructive changes (drop/rename column, change type, NOT NULL on existing) must be split across TWO deploys** — **expand/contract**:
  1. **Expand:** add the new shape (nullable). Ship code that writes both old + new, reads new-or-old. Old code keeps working.
  2. **Contract (a later deploy, after all code uses the new shape):** drop the old column.
- **Never** drop/rename a column in the same deploy as the code that stops using it — it breaks live blue traffic before the flip.
- `migrate --force` was removed from `docker-entrypoint.sh` on purpose — do not re-add it.

### Key Models
| Model | Key Fields / Notes |
|---|---|
| `User` | `role_id` (legacy), many-to-many `roles`, `division_id`, `office_id`, `salary_grade`, `salary_step`, `status`, `emp_category` |
| `Division` | `division_chief_id`, `status` (active/inactive) |
| `Office` | belongs to `Division` |
| `Role`, `Permission` | RBAC — pivot tables `role_user`, `permission_role` |
| `FacultyLoading\SchoolYear` | `name` (e.g. "2025-2026"), `is_current` boolean — used by Class Record locking |
| `HR\LeaveApplication` | `status`: pending / forwarded / approved / rejected |
| `ClassRecord\ClassRecord` | `school_year_id` FK → `school_years.id`; `isCurrentSchoolYear()` helper |

---

## Frontend Conventions

### Vue Component Pattern
```vue
<script setup>
import { ref, computed, watch } from 'vue'
import { Head, usePage, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { SomeIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ items: Array })
</script>

<template>
  <Head title="Page Title" />
  <AdminLayout title="Page Title">
    <!-- content -->
  </AdminLayout>
</template>
```

### Forms
```js
// Inertia useForm (for standard Inertia form submissions)
const form = useForm({ name: '', status: 'active' })
form.post(route('resource.store'), { preserveScroll: true, onSuccess: () => closeModal() })

// axios JSON (for API endpoints / file uploads as base64)
const { data } = await axios.post(route('resource.store'), { field: value, photo_base64: dataUri })

// NEVER use FormData with multipart/form-data — Cloudflare WAF will block it
```

### Locale & Currency
```js
Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
```

### Pagination (local)
```js
const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return filtered.value.slice(start, start + PER_PAGE)
})
```

### Tailwind Conventions
- Input: `rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full`
- Primary button: `bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium`
- Table/section headers: `text-xs font-semibold text-slate-500 uppercase tracking-wide`

---

## Modules Quick Reference
| Module | Key Routes | Controller / Notes |
|---|---|---|
| HR Leave | `hr.leave.*` | `HR\LeaveApplicationController` — 3-stage approval, auto DTR sync |
| HR Employees | `hr.employees.*` | `UserController` |
| DTR / Attendance | `hr.dtr.*` | `HR\DtrRecordController` — travel flag, gate pass deduction |
| WFH Attendance | `hr.wfh.*` | `WFHAttendanceController` — photos stored in S3, served via proxy |
| Payroll | `payroll.*` | `Payroll\PayrollRunController` |
| IPCR / PMS | `ipcr.*`, `pms.*` | `IPCRController`, `PMSController` |
| Faculty Loading | `faculty-loading.*` | `FacultyLoading\*` — uses `SchoolYear` model |
| Class Record | `class-records.*` | `ClassRecord\*` — locked by SchoolYear, CSV bulk import |
| CSM Feedback | `csm.*` | Polymorphic — `csm_responses` with `respondable_type/id` |
| PDS | `pds.*` | Includes Work Experience Sheet (WES) tab |
| Recruitment | `recruitment.*` | `Recruitment\*` |
| SALN | `saln.*` | `SALN\*` |
| Users (Admin) | `users.*` | `UserController` |
| IT Job Requests | `it-job-requests.*` | 3-day filing rule for Technical Assistance on Events |
| Facility Requests | `facility-requests.*` | 3-day filing rule |
| Official Issuances | `issuances.*` | Tiptap editor, TCPDF+FPDI scan stamping, QR code, PIN signing, queue-based PDF+email, `IssuancePermissionSeeder` |
| Document Tracking | `document-tracking.*` | `DocumentTrackingController` — internal/external docs, Google Drive attachments, routing templates (sequential/parallel/manual) |
| Developer Info | `GET /developer` | Public page (no auth) — `Developer.vue`; profiles for Junlou Tordos + Michael Francisco |

---

