# AI usage

Cursor, in this workspace, wrote the PHP import core, the PostgreSQL staging and apply path, the CLI, the HTTP API, the React UI, and the automated tests. It also ran the PHP suite against `sync_test` and the Vitest suite in `web/`.

ChatGPT was used to interpret the sample file before that classification was locked in. Its count of the sample was 33 creates on an empty database. That count is wrong. `sample/enrolments_sample.csv` has 36 data rows:

- Line 5, `john@example.com@example.com`, fails email validation.
- Line 10 has an empty `last_name`.
- Lines 15 and 16 are both `user15@example.com` on `ENG120`, one as `assistant` and one as `teacher`. Both are role conflicts. Counting only one of those two rows as excluded is what produces 33.

The other 32 rows are creates. `StagingClassificationTest::testSampleFileOnAnEmptyDatabase` asserts 32 `create` / `ok`, one `invalid_email`, one `missing_field`, and two `role_conflict_in_file`. A later import of the same file through the running UI previewed those 32 rows as `unchanged` and left the enrolment count at 32.
