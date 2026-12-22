# IPCR Rating Chain, Phase 1 (Chain Map) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR can configure who rates whom, see it as a map, check any person, and fix gaps, before any rating behaviour changes.

**Architecture:** Rules live in one table. A read-only row builder lists what a person would be rated on, and a resolver turns each row into a rater with a reason. The HR screen is a view over those three. Phase 2 will store the resolver's answer on IPCR items.

**Tech Stack:** Laravel 12, PHPUnit, Inertia 2, Vue 3 `<script setup>`, Tailwind 3, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-22-ipcr-rating-chain-design.md`

## Global Constraints

- Phase 1 changes no ratings, scores, statuses or who may rate. The only behaviour change is that OCD cannot generate an IPCR.
- Migrations are additive only. Seeding happens in a migration, is safe to run twice, and never overwrites an edited rule.
- IPCR V1 keeps reading `work_distribution_plans.rated_by`; the column is not changed.
- Permission: `ipcr.v2.rating-chain.manage`, granted to `HR` and `Administrator`.
- UI: white cards, navy text, one blue for actions, no gradients; works at 390px and in night mode (`dark` class).
- Nobody is ever resolved as their own rater.
- Tests run from the app folder against a private database: `DB_HOST=127.0.0.1 DB_DATABASE=bugsaymis_test_ipcr DB_USERNAME=root DB_PASSWORD=root OTEL_SDK_DISABLED=true vendor/bin/phpunit <files>`. One PHPUnit run at a time.
- Commit on `devoct2026`, staging files by name. Never push. Leave other sessions' uncommitted files alone.

## Review Focus

1. A designation code in production differs from development: the chain map must list it as "no rule", not fail.
2. A rater position with two holders: flagged, and the same holder is picked every time.
3. Rules that point at each other (A rates B, B rates A) with both positions vacant: ends at the Campus Director.
4. No current academic term, or nobody holds OCD: rows show "No rater found", no error.
5. A person with several roles (Unit Head who is also a committee chair and ALP adviser): every row gets its own rater.

---

### Task 1: Rules table, plan columns and default chain

**Files:**
- Create: `database/migrations/2026_12_22_160000_create_ipcr_rater_rules_table.php`
- Create: `database/migrations/2026_12_22_160100_seed_ipcr_rating_chain.php`
- Create: `app/Models/IPCRV2/IpcrRaterRule.php`
- Create: `app/Services/IPCRV2/Rating/DefaultRatingChain.php`
- Test: `tests/Feature/IPCRV2/Rating/DefaultRatingChainTest.php`

**Interfaces:**
- Produces: `IpcrRaterRule` with `match_type`, `match_id` (unsigned, 0 = not tied to a record), `rater_type`, `rater_ref` (nullable string), `covers_teaching` (bool), `is_active`. Unique (`match_type`, `match_id`).
  - `match_type`: `teaching`, `research`, `designation`, `designation_category`, `work_plan`, `committee_chair`, `committee_member`.
  - `rater_type`: `supervisor`, `designation` (ref = designation id), `role` (ref = role name), `academic_unit_head`, `committee_chair`, `campus_director`, `user` (ref = user id).
- Produces: `DefaultRatingChain::apply(): int` (number of rules created).
- Produces: `work_distribution_plans.quality_applies`, `efficiency_applies`, `timeliness_applies`, boolean, default true; added to the model's `$fillable` and casts.

- [ ] **Step 1: Write the failing tests** — create the designations each case needs, then assert the rule made.

```php
public function test_default_rules_follow_the_approved_chain(): void
// ALP-* (category "ALA Advisory")            -> designation COORD-ALP
// COORD-ALP, COORD-SCALE, COORD-LeAP, COORD-GPTA, COORD-ALUMNI, COORD-HRG7&8, SG -> designation ACIDSA
// COORD-LMS, COORD-SIPAYP, COORD-SIPSYP, COORD-TLO -> designation ACIDAA
// COORD-DRRM, COORD-EXTERNAL, SCO-789        -> campus_director
// category "Academic Unit Head"              -> designation ACIDAA, covers_teaching
// ACIDAA, ACIDSA                             -> role "CID Chief", covers_teaching
// CID-Chief, SSD-Chief                       -> campus_director, covers_teaching
// HRA-G7-A, HRA-G8-B -> COORD-HRG7&8; HRA-G9-A, HRA-G10-C -> COORD-HRG9&10; HAC-G11-A, HAC-G12-B -> COORD-G11&12
// category "SCALE Advisory" -> COORD-SCALE; "LeAP Advisory" -> COORD-LeAP
// category "Research Advisory" -> designation AUH-RES
// category "Special Assignment" -> campus_director; ASSD -> designation SSD-Chief; ASST-FAD -> role "FAD Chief"
// teaching -> academic_unit_head; research -> designation AUH-RES
// committee_chair -> campus_director; committee_member -> committee_chair

public function test_applying_twice_creates_nothing_new_and_keeps_an_edited_rule(): void
// apply(); set ALP category rule to campus_director; assertSame(0, apply()); rule still campus_director

public function test_a_missing_designation_is_skipped(): void
// no COORD-ALP designation: apply() succeeds and makes no ALP rule
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Feature/IPCRV2/Rating/DefaultRatingChainTest.php` — Expected: FAIL, class `DefaultRatingChain` not found.
- [ ] **Step 3: Implement** the migrations, model and `DefaultRatingChain` (match designations by `code`, categories by `name`; `firstOrCreate` on `match_type` + `match_id`). The seed migration calls `apply()`.
- [ ] **Step 4: Run the same command** — Expected: PASS.
- [ ] **Step 5: Commit** `feat(ipcr): rating chain rules and default chain`

---

### Task 2: What a person is rated on

**Files:**
- Create: `app/Services/IPCRV2/Rating/RowSource.php`, `app/Services/IPCRV2/Rating/RowSourceBuilder.php`
- Test: `tests/Feature/IPCRV2/Rating/RowSourceBuilderTest.php`

**Interfaces:**
- Produces: `final readonly class RowSource { string $kind; string $label; ?int $designationId; ?int $committeeId; ?int $planId; }` with kinds `teaching`, `research`, `designation`, `committee_chair`, `committee_member`, `personnel_plan`, `other`.
- Produces: `RowSourceBuilder::forPerson(User $user, AcademicTerm $term): Collection<int, RowSource>` — read-only; works before anyone generates an IPCR.

Grouping follows `EmployeeFunctionSyncService::syncForUser` (teaching load = no designation and type `teaching`; committee load rows mirrored by a seat are dropped; personnel plans from `plan_user`). A row with several tagged plans yields one `RowSource` per plan. Committee role `chairperson` or `co_chair` is `committee_chair`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_it_lists_teaching_designation_committee_and_personnel_rows(): void   // kinds and labels
public function test_two_subjects_make_one_teaching_row_and_a_committee_seat_is_counted_once(): void
public function test_a_designation_with_two_plans_gives_two_sources(): void
public function test_it_writes_nothing(): void   // EmployeeFunction::count() unchanged
```

- [ ] **Step 2: Run** — Expected: FAIL, class not found.
- [ ] **Step 3: Implement** `RowSourceBuilder`.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `feat(ipcr): list what a person is rated on`

---

### Task 3: Rater resolver

**Files:**
- Create: `app/Services/IPCRV2/Rating/RaterResolver.php`, `app/Services/IPCRV2/Rating/RaterResolution.php`
- Test: `tests/Feature/IPCRV2/Rating/RaterResolverTest.php`

**Interfaces:**
- Consumes: `IpcrRaterRule`, `RowSource`, `IPCRWorkflowService::immediateSupervisorFor(User)` and `academicUnitHeadFor(User)`.
- Produces: `final readonly class RaterResolution { ?User $rater; string $reason; array $flags; }` — flags: `no_rule`, `self_escalated`, `vacant_escalated`, `two_holders`, `no_rater`.
- Produces: `RaterResolver::resolve(User $ratee, RowSource $source, AcademicTerm $term): RaterResolution`.

Order: work plan rule → ratee-position override → designation rule or committee rule → category rule → primary supervisor → Campus Director.

- Ratee-position override (kinds `teaching`, `research`): a `covers_teaching` rule for a designation the ratee holds this term, or its category. A Division Chief (`divisions.division_chief_id`) always goes to the Campus Director for these kinds.
- Sub-committee chair: resolves to the parent committee's chair (current behaviour in `CommitteeAccess::canRateAssignment`), else the `committee_chair` rule.
- Committee chair of a committee: active seat with role `chairperson` for the term, else `committees.head_id`.
- Designation holders: `load_assignments` of the term; inactive users do not count; with two, take the latest assignment id and flag `two_holders`.
- Self or vacant: apply the rule of the rater position (that designation, then its category; for `academic_unit_head`, the ratee's own Unit Head designation; for `committee_chair`, the `committee_chair` rule). Track visited positions; finish at the Campus Director. If the Director is the ratee or nobody holds OCD: `rater = null`, flag `no_rater`.
- `reason` is plain words for the screen, e.g. "Club adviser rule", "Ratee is the Unit Head", "ALP Coordinator is vacant".

- [ ] **Step 1: Write the failing tests** (seed with `DefaultRatingChain`)

```php
#[DataProvider('chain')] public function test_each_line_of_the_approved_chain(string $scenario, string $expectedRater): void
// faculty teaching->unit head; unit head teaching->ACIDAA; ALP adviser->ALP coordinator; ALP coordinator->ACIDSA;
// ACIDSA teaching->CID chief; CID chief teaching->director; committee member->chair; committee chair->director;
// sub-committee chair->parent chair; SCO/DRRM/External->director; no rule->primary supervisor
public function test_a_work_plan_rule_beats_the_designation_rule(): void
public function test_a_vacant_coordinator_passes_up_to_the_assistant_chief(): void
public function test_nobody_resolves_to_themselves(): void
public function test_two_holders_are_flagged_and_the_choice_is_stable(): void
public function test_rules_that_point_at_each_other_end_at_the_director(): void
public function test_no_ocd_holder_means_no_rater_without_an_error(): void
public function test_one_person_with_three_hats_gets_a_rater_per_row(): void
```

- [ ] **Step 2: Run** — Expected: FAIL, class not found.
- [ ] **Step 3: Implement** the resolver with per-request memo of rules and holders.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `feat(ipcr): resolve who rates each row`

---

### Task 4: Chain overview and health check

**Files:**
- Create: `app/Services/IPCRV2/Rating/RatingChainOverview.php`
- Test: `tests/Feature/IPCRV2/Rating/RatingChainOverviewTest.php`

**Interfaces:**
- Produces: `RatingChainOverview::nodes(AcademicTerm $term): array` of `['key','title','holders'=>[names],'parent_key','rates'=>[labels],'vacant'=>bool]`, root key `campus_director`.
- Produces: `RatingChainOverview::health(AcademicTerm $term): array` with keys `vacant`, `two_holders`, `no_rule` (designations), `unmapped_plans` (count of plans with `rated_by` text and no `work_plan` rule), `no_rater` (people and row labels), `self_escalations`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_nodes_form_one_tree_under_the_campus_director(): void   // every parent_key exists; no cycles
public function test_health_lists_vacancies_double_holders_and_designations_without_a_rule(): void
public function test_health_counts_work_plans_still_unmapped(): void
```

- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement** both methods.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `feat(ipcr): rating chain overview and health check`

---

### Task 5: Permission, routes and controller

**Files:**
- Create: `app/Http/Controllers/IPCRV2/RatingChainController.php`
- Create: `database/migrations/2026_12_22_160200_seed_ipcr_rating_chain_permission.php`
- Modify: `routes/ipcr-v2.php`, `database/seeders/IpcrV2PermissionSeeder.php`
- Test: `tests/Feature/IPCRV2/Rating/RatingChainControllerTest.php`

**Interfaces:**
- Produces routes, all behind `permission:ipcr.v2.rating-chain.manage`:
  - `GET /ipcr-v2/rating-chain` (`ipcr-v2.rating-chain.index`) renders `IPCRV2/RatingChain/Index` with `term`, `nodes`, `health`, `rules`, `options`, `legacyRaters`.
  - `GET /ipcr-v2/rating-chain/check/{user}` (`…check`) returns JSON `rows: [{label, kind, rater_name, reason, flags}]`.
  - `POST /ipcr-v2/rating-chain/rules` (`…rules.save`) upserts by match; `DELETE …/rules/{rule}` (`…rules.destroy`).
  - `POST /ipcr-v2/rating-chain/map-legacy` (`…map-legacy`) takes `rated_by`, `rater_type`, `rater_ref`; creates `work_plan` rules for plans with that exact text that have none.
- `legacyRaters`: `[{text, plans, unmapped, suggestion}]`. Suggestions only: "Division Chief", "Immediate Head", "Committee Head", "Campus Director", "OCD", "FAD Chief" and their obvious typos; otherwise null.

- [ ] **Step 1: Write the failing tests**

```php
public function test_hr_can_open_the_chain_and_a_division_chief_cannot(): void   // 200 / 403
public function test_saving_a_rule_twice_for_one_match_updates_it(): void
public function test_a_rule_with_a_missing_reference_is_rejected(): void         // designation/role/user must exist
public function test_mapping_old_text_makes_rules_only_for_unmapped_plans(): void
public function test_check_returns_a_rater_and_reason_per_row(): void
public function test_the_screen_and_check_still_load_with_no_current_academic_term(): void   // 200, empty rows
```

- [ ] **Step 2: Run** — Expected: FAIL, route not defined.
- [ ] **Step 3: Implement** controller, routes, permission (seeder and migration) and `AuditLogger` entries for rule save, delete and mapping.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `feat(ipcr): rating chain endpoints for HR`

---

### Task 6: Rating Chain screen

**Files:**
- Create: `resources/js/Pages/IPCRV2/RatingChain/Index.vue`, `resources/js/Components/IPCRV2/RatingChain/ChainTree.vue`, `RuleModal.vue`, `PersonCheck.vue`, `LegacyMapping.vue`
- Create: `resources/js/Utils/ratingChain.js`
- Modify: `resources/js/Layouts/navigation.js` (label "Rating Chain", after "PMT Review (V2)")
- Test: `tests/js/ratingChain.test.mjs`

**Interfaces:**
- Consumes: Task 5 props and routes.
- Produces: `buildTree(nodes)` returning nested `children`; `healthItems(health)` returning `[{level:'ok'|'warn', text}]`.

Four tabs as in the approved mockup: Chain (tree and detail panel), Rules, Check a person, Old "Rated By" text.

- [ ] **Step 1: Write the failing tests**

```js
test('nodes nest under the campus director in a stable order')
test('a node whose parent is missing is kept under the root')
test('health shows OK lines when nothing is wrong and counts when something is')
```

- [ ] **Step 2: Run** `node --test tests/js/ratingChain.test.mjs` — Expected: FAIL, module not found.
- [ ] **Step 3: Implement** the utility, screen and menu entry; run `php artisan ziggy:generate` in the container if `ziggy.js` is tracked.
- [ ] **Step 4: Run** `npm run test:js && npm run build` — Expected: all pass, build succeeds.
- [ ] **Step 5: Screenshot** each tab with sample data through a throwaway Vite preview at 1280px, 390px and night mode; remove the preview files.
- [ ] **Step 6: Commit** `feat(ipcr): rating chain screen`

---

### Task 7: Work plan rater and Q/E/T ticks; no IPCR for the Director

**Files:**
- Modify: `app/Http/Controllers/WorkDistributionPlanController.php`, `resources/js/Pages/PerformanceManagement/WorkDistributionPlans.vue`, `resources/js/Composables/useWorkDistributionPlans.js`
- Modify: `app/Services/IPCRV2/IpcrV2GenerationService.php`
- Test: `tests/Feature/IPCRV2/Rating/WorkPlanRaterTest.php`, `tests/Feature/IPCRV2/IpcrV2GenerationServiceTest.php`

**Interfaces:**
- `store`/`update` accept `quality_applies`, `efficiency_applies`, `timeliness_applies` (boolean, at least one true) and `rating_rater: {rater_type, rater_ref}|null`. The rater is saved only for users with `ipcr.v2.rating-chain.manage`; null removes the plan's rule.
- The form keeps "Rated By" (V1) and adds "Rating chain rater" and three "applies to this target" ticks, with a note that the ticks take effect in phase 2.
- `generationBlocker` receives the user and returns `['employee_function' => 'The Campus Director has no IPCR; the OPCR covers the Director.']` for an OCD holder.

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_plan_saves_its_ticks_and_rater(): void
public function test_a_plan_with_no_column_ticked_is_rejected(): void
public function test_editing_a_plan_without_the_permission_leaves_its_rater_rule_alone(): void
public function test_the_campus_director_cannot_generate_an_ipcr(): void
```

- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the whole `tests/Feature/IPCRV2` folder, `npm run test:js` and `npm run build` — Expected: all pass.
- [ ] **Step 5: Commit** `feat(ipcr): work plan rater and rating columns; no IPCR for the Director`
