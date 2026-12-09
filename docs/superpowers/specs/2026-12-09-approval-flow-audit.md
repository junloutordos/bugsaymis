# Approval-flow audit for delegation of authority

Source: `app/Services/ApprovalInboxService.php` (line numbers on `main` at 2026-12-09) and the module controllers that perform each stage. Purpose: decide what a delegate may do, and where Phase 2/3 must hook in. Controller action names are listed so Phase 2 starts from the right method; each is re-read before it is edited.

## Findings that shape the design

1. **The Inbox decides "who is the approver" with role flags plus identity scoping**, not one rule: `isDivisionChief` (role + `Division.division_chief_id` scope, line 156), `isFADChief` (position contains "FAD" or role), `isGSUHead`, `isOCD`, `isCidChief`, `isAcidaa` (designation), `isAuh` (`academic_units.head_user_id`, line 586), gate-pass `unit_head_id` (line 195), plus identity stages (SCM, ALP, ILA monitoring, Work Substitution supervisor). Administrator is the union of all flags (lines 143-152).
   **Phase 2 hook for the Inbox:** build the "Delegated to me" section by running the same stage logic for each delegator (a second `ApprovalInboxService` instance per `ApprovalAuthority::actingForIds()`), tagging every item with the delegation. This reuses all stage rules and cannot drift.
2. **Many approvals also run through emailed signed links** (`approveByDivisionChief(..., $chief)`, `approveByOCD`, `approveByFAD`, `approveByGSU` in the request controllers). The link is bound to the approver's id. These links must stay valid for the delegator only; a delegate acts in-app, and approver emails must also reach the delegate while a delegation is in force. (Not in Phase 1.)
3. **Actions check authorization again in the controller** (e.g. `LeaveApplicationController::approve`, line 324; `ITJobRequestController::approveByDivisionChief`, line 753). The Inbox listing and the action must both learn delegation, or the delegate sees items they cannot act on.
4. Several stages already **escalate when the requester is the approver** (`RequestAccess`): this matches the "never your own request" delegation rule and needs no new logic beyond using `ApprovalAuthority::capacityFor(..., $requesterId)`.

## Non-delegable approvals (proposed; owner to confirm)

- The delegate's **own records and requests** (they escalate).
- **SALN and PDS filings** (personal declarations).
- **Payroll certification steps that use the approver's PIN as a personal certification** (payroll workbench).
- **Approving, revoking or editing a delegation itself** (Administrator only).
- **Administrator-only system actions** (MFA reset, role changes) — Administrators are never delegators.
- **SCM packet signatures and ALP/ILA officer signatures are tied to a named role holder** (own-role signing: Inbox line 548 says "always the person's own role — admins sign none"). Proposed: **not delegable** in Phase 1-3 unless the owner decides otherwise, since these carry the signer's personal certification.

## Eligible approver sources (proposed; owner to confirm)

Roles (names as in `roles`): `DivisionChief`, `FAD Chief`, `GSU Head`, `OCD`, `CID Chief`; structural: `Division.division_chief_id`, `HR\UnitHead`, `AcademicUnit.head_user_id` (current school year), ACIDAA designation holders. `Administrator` is never a delegator.

## Matrix

| # | Inbox `type` | Approver resolved by | Inbox ref | Action methods (re-read in Phase) | Delegable | Phase |
|---|---|---|---|---|---|---|
| 1 | leave_applications | AUH recommender (`IPCRWorkflowService::leaveRecommenderFor`), Division Chief, OCD, HR Officer (`hr.leave.approve`) | 171, 208-327, 427, 566 | `HR\LeaveApplicationController::approve` (324) | Yes (recommend/approve stages); HR Officer stage yes | 2 |
| 2 | leave_cancellations | `hr.leave.cancel.force` / stage owner | 573-657 | `decideCancellation` (570) | Yes | 2 |
| 3 | gate_passes | Unit Head (`unit_head_id`), Division Chief, OCD | 193, 296-304, 422 | `HumanResource\GatePassController` | Yes | 2 |
| 4 | gate_pass_cancellations | `hr.gatepass.cancel.force` | 660-677 | `GatePassController` | Yes | 2 |
| 5 | it_job_requests | Division Chief (`divisionchief_id`), OCD | 208-218, 398 | `ITJobRequestController::approveByDivisionChief` (753), `approveByOCD` (845), signed variants (291, 409) | Yes (in-app); links stay delegator-only | 2 |
| 6 | vehicle_requests | Division Chief, FAD Chief, GSU Head, OCD | 224-235, 335, 358, 404 | `VehicleRequestController::approveInApp` (233), `fadApproveInApp` (795), email variants | Yes | 2 |
| 7 | facility_requests | Division Chief, FAD, GSU, OCD (incl. escalation) | 250, 340, 363, 382-409 | `FacilityRequestController::approveInApp` (454), `fadAction` (1081), `approveByGSU` (641) | Yes | 2 |
| 8 | work_requests | Division Chief, FAD, GSU | 256-267, 345, 368 | `WorkRequestController::approveInApp` (229), `approveInAppGSU` (469), `fadAction` (756) | Yes | 2 |
| 9 | service_requests | Division Chief, FAD | 282, 350 | `ServiceRequestController::approveInApp` (306), `fadAction` (660) | Yes | 2 |
| 10 | messengerial_requests | Division Chief, OCD | 292, 418 | `MessengerialController::divisionChiefAction` (422) | Yes | 2 |
| 11 | hr_document_requests | OCD | 388 | HR document request controller | Yes | 2 |
| 12 | coa_requests | OCD | 393 | COA visit controller | Yes | 3 |
| 13 | pms_schedules | OCD | 432 | PMS controller | Yes | 3 |
| 14 | class_schedules | OCD | 437 | `FacultyLoading\ClassScheduleApprovalController` | Yes | 3 |
| 15 | computer_lab_schedules | CID Chief | 441-445 | lab schedule approval controller | Yes | 3 |
| 16 | assessment_deletion_requests | ACIDAA | 449-458 | class record deletion approval | Yes | 3 |
| 17 | class_record_quarters / unlock requests | AUH / ACIDAA / CID Chief stages | 461-478 | `ClassRecord\QuarterApprovalService` (already consults module delegation) | Yes, via new `approvals` scope in addition to the existing module delegation | 3 |
| 18 | wat_reviews | ACIDAA, CID Chief | 482-495 | `ClassRecord\WatReviewService` | Yes | 3 |
| 19 | submission_rating_reports | ACIDAA, CID Chief | 498-510 | submission rating controller | Yes | 3 |
| 20 | ila_compliance_summaries | CID Chief, OCD | 513-525 | ILA compliance controller | Yes | 3 |
| 21 | ila_monitoring_reports | Homeroom Coordinator → ACIDAA → CID Chief (identity) | 528-535 | ILA monitoring controller | Yes for ACIDAA/CID Chief stages; coordinator stage no (role-holder signature) | 3 |
| 22 | rh_housekeeping_batches | SSD Chief | 537-545 | housekeeping controller | Yes | 3 |
| 23 | scm_packet_signatures | Own sign-off role | 548-550 | SCM signing | **No** (personal certification) | — |
| 24 | alp_cycles / alp_reports / alp_certificates / alp_anecdotals / alp_activities | Coordinator, DSA Chief, Campus Director (`alp.approve`) | 552-554, 1338-1540 | ALP controllers | Review/recommend yes; **accreditation signature no** pending owner decision | 3 |
| 25 | work_substitution_plans | Teacher's supervisor (admins see all) | 557-563 | work substitution controller | Yes | 3 |
| 26 | delegation_requests (new) | Administrator only | — | Delegation controller (Phase 1) | **No** | 1 |

Coverage: the Inbox declares 28 distinct `type` values (`grep -o "'type' => '[a-z_]*'" app/Services/ApprovalInboxService.php | sort -u | wc -l`); all 28 appear above (the five `alp_*` types under row 24; `leave_cancellations` and `gate_pass_cancellations` are rows 2 and 4). `class_record_quarters` and `class_record_unlock_requests` are added through `addTab` helpers outside the `normalise*` list and are covered by row 17.

## Phase 2 / 3 order

Phase 2: rows 1-11 (the high-volume HR and facilities flows) plus the Inbox "Delegated to me" section, the action dialog capacity line and signature stamping. Phase 3: rows 12-22, 24 (review stages), 25, then final owner decisions on rows 21, 23 and 24.
