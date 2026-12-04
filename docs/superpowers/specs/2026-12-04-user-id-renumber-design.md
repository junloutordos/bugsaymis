# Renumber production user IDs 999078–999099 to 518–530, keeping signatures

Status: DRAFT, awaiting approval. No code or data changed.

## Mapping
999078→518, 999087→519, 999088→520, 999089→521, 999091→522, 999092→523, 999093→524,
999094→525, 999095→526, 999096→527, 999097→528, 999098→529, 999099→530. User 517 unchanged.
Next ID afterwards: 531. Match by ID **and** name; stop if the set of users above 517 differs.
Production only: dev uses some of these IDs for different people.

## Trace result (code reading, not yet tested)
- `DigitalSignatureService::verify()` checks `document_hash|token|signer_id`. Changing `signer_id` alone breaks it.
- SCM packet, character sheet and admission slip content hashes include user IDs, but no code found
  that recomputes and compares them.
- Hashes that are recompared (PDS, issuance, COA, ALP forms, quarter approval, WAT, payroll) showed no
  user ID in the builders read. ALP form snapshot and PDS child rows to be confirmed by the test.
- Class schedule and computer lab approval compare a schedule hash; confirm whether pending batches
  contain teacher IDs.

## Design
1. **Deploy first (additive):** nullable `digital_signatures.signed_as_id`. `verify()` uses
   `signed_as_id ?? signer_id`. Signature, document hash, token and signed_at are never rewritten.
2. **Mapping table** `user_id_renumberings` (old_id, new_id, name, applied_at), same deploy.
3. **Renumber script** (inspect / dry / apply, one transaction, S3 backup and RDS snapshot first):
   - copy `users` row IDs, all foreign keys to `users`, and the non-FK columns found in the production
     scan, filtered by their `*_type` column where shared with other record types
   - set `signed_as_id` = old where `signer_id` is renumbered and `signer_type` is not Student
   - working JSON read for lookups: `scm_packets.teacher_roster`, admission slip `signer_ids`,
     `signers`, `notified_user_ids`, signature metadata keys such as `teacher:<id>`
   - reset AUTO_INCREMENT after commit
4. **Left unchanged as signed evidence:** `scm_packets.snapshot`, admission slip `subjects_snapshot`,
   audit log old/new values and URLs, stored S3 paths. Reading old IDs from these uses the mapping table.
5. **Not touched:** `audit_logs.id`, `notifications.id`, Pulse data. Cache cleared. Failed jobs that
   mention old IDs must not be retried.
6. **17 older audit entries** on 518–530 stay; the cutover date in the mapping table tells them apart.

## Open items to close before the dry run
- Every reader of `scm_packets.snapshot` and `subjects_snapshot`: does any look up a user by ID?
  (Admission slip teacher IDs are read when signers are built.)
- Type column and values for each shared column.
- Whether any page authorises file access from the ID inside an S3 path.
- Whether production signs with KMS or HMAC (the design works for both).

## Test plan
1. Unit: a signature with `signed_as_id` verifies; tampering with it fails; student signatures unaffected.
2. Rehearsal on a scratch copy of dev, seeded with signed SCM packet, character sheet, admission slip,
   PDS, gate pass and ALP form for a renumbered user.
3. Record verify result and "changed since signing" state for every affected document before and after.
   Pass: identical.
4. No reference to an old ID remains outside the list in step 4 of the design.
5. Production dry run (rolled back) reporting row counts and the before/after verification comparison.
6. After apply: same comparison, a new test account gets 531, affected users sign in.

## User impact
Sign in again. The one account with a passkey registers it again.

## Rollback
Restore from the RDS snapshot, or run the script with the mapping reversed.
