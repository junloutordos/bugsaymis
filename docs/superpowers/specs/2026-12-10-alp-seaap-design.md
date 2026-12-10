# SEAAP — Student Evaluation of ALP Adviser Performance (SWR-2026-0078)

Approved by Junlou on 2026-12-10 (option A and the listed defaults).

## Why
BOT Resolution 2025-06-163 compliance, a supporting document for the adviser's IPCR, and a student clearance item.
Source instrument: "DRAFT 1 (SEAAP).docx" (20 ratings of 1–5, two open questions, a data privacy notice).

## Goals
- A club member answers once per semester in the Student Portal, anonymously; the adviser is filled in from the roster.
- The ALP Coordinator opens and closes the evaluation, follows completion, moderates comments, releases results.
- Each adviser sees their own released result; a PDF per adviser and a consolidated PDF/Excel exist.
- The "ALA / Club Adviser" clearance item stays on hold until the student has submitted.

## Non-goals
Writing into IPCR scores. Editing the questionnaire in the app. Word ratings for averages. Reminder emails. Mobile-app (API) screens.

## Approaches considered
- **A (chosen): own section under ALP.** New tables, copies the teacher-evaluation anonymity pattern, no risk to it.
- B: extend teacher evaluation. Its tables are keyed on subject, load and grade level and carry CID release steps.
- C: one AMS activity per club. Stores who answered each response and has fixed questions.

## Decisions
- All 22 questions are required.
- Anonymity: responses carry no student, task or time, and have random (v4) ids; tasks record only the submission date.
  Unsubmitted drafts are deleted at the first release.
- Advisers never see names; they see comments only when at least 5 students responded.
- Campus network only by default; the coordinator can switch it off per evaluation.
- Manage (create, open, close, moderate, release): ALP Coordinator (COORD-ALP designation or `alp.coordinate`),
  `alp.manage`, Administrator. See all results: those plus the ACIDSA and the Campus Director.
- Dimensions (to be confirmed by the requester): instruction 2,3,5,6,7,10 · engagement 1,4,11–14 ·
  assessment 8,9,17 · environment 15,16,18–20.
- Dimension mean = mean of its item means; overall = mean of the 20 item means. Two decimals.

## Builder's calls
- The questionnaire lives in `config/seaap.php`; each period stores its `instrument_version`.
- Tables: `seaap_periods` (one per academic term), `seaap_tasks` (one per student per period),
  `seaap_responses`, `seaap_releases` (one per period, club and adviser, so a mid-semester change of adviser keeps each one's answers
  apart). Scores are shown only after closing, so nobody can watch them move one student at a time. Results are computed on read; a closed period
  cannot be reopened while any result is released, so released numbers cannot move.
- Only one evaluation can be open at a time.
- Staff viewing the portal as a student cannot open or answer the form.
