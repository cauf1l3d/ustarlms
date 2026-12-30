# CI after production source reconciliation (2026-12-30)

The verified production-code snapshot is the reconciliation commit 3f4b97c91670c1db42ec9822c16aa51ca99c1fd9. The reported plugin source and installed database version are local_ustar 2026122800. This source identity is not evidence that a fresh installation, upgrade, full host or every function has passed acceptance.

## Required pull request gates

- Current PR gate aggregates source PHP 8.2/8.3, both native Studio browser runtimes, native route editor HTTP, Connect DB when its scope changes, and current-native when the reconciled application/stage test scope changes. Unknown or absent scope outputs fail closed, not skip.
- Current-native runs first supported Moodle runtime 5.1.1 and patch runtime 5.1.8 using existing disposable, network-isolated Compose services and the immutable reconciled source baseline. It compares upgraded, repeat-upgraded and fresh schemas, then runs the required task, role, communication, home, library, material, rewards and notification PHPUnit suites. It records exact candidate SHA and source hashes. A stale non-descendant of the reconciled baseline cannot silently pass this gate.
- The QA-OPS-01 fail-closed source-check regression runs explicitly in source CI, in addition to the existing full source checks.
- Full RC (label or manual dispatch) preserves the historical migration/rollback, frozen release artifact, native Moodle DB and Connect gates. Current-native is also required when within its scope. It is not replaced by a source check or by a green ordinary PR. Label or manual run an RC when releasing.

## Scope and reproducibility

Current-native is triggered by current source / stage-contract changes on PRs into main; docs-only changes don't spend a new Docker matrix. Historical packaging workflows remain scoped to their intended release lines or manual dispatch: they build exact old-baseline packages and are not generalized indiscriminately to deploy current source. Existing checks are not weakened. No production credentials, endpoints, mounts or host writes are introduced. All database and application data are synthetic, local to the disposable runner.

The source reconciliation PR fixes context-index regeneration, a scoped console dependency audit, and the changed mobile/widget UI test contracts while keeping the original verified source snapshot as its parent. A real failure must remain red; never change assertions merely to bypass an actual behavior regression.

This document describes CI coverage, not a passed native CI run. Actual workflow conclusions must be read from the exact head being reviewed.
