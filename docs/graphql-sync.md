# Incremental GraphQL acquisition

Enable record-level analytics and migrate CAPS. The migration installs transactional
change tracking on the primary CAPS database; the configured analytics connection
must see that same database and be allowed to SELECT revision metadata from
`caps_change_sequence` and `caps_change_events`. A replica must be transactionally
consistent; use the primary for synchronization if replica lag is possible.

1. Capture `{ changeWatermark }` before the full proposal and reference scan.
2. Enumerate existing records by ID, storing the result locally.
3. Poll with the captured cursor:

```graphql
query Changes($after: String, $until: String) {
  proposalChanges(after: $after, until: $until, limit: 100) {
    rows { revision proposalId operation category changedAt }
    nextCursor watermark hasMore
  }
}
```

For the first request omit until. Keep the returned watermark as until for
subsequent pages in the same poll. Fetch UPSERT proposal IDs with `proposal(id)`
or `proposals(ids:[...])`; DELETE means remove locally. Commit local data and
the nextCursor atomically. Duplicate events are permitted. A missing upsert ID
may have since been deleted, so process it as absent. After hasMore is false,
poll again without until, starting from the last nextCursor.

Also poll referenceChanges with its own cursor. It reports user, course,
curriculum, degree, group, tag, form/template, document, session and defense
events (entityId, resource, operation, category). Refresh dependent proposal
snapshots or store references normalized and join locally. A membership change
can affect both sides; refresh course/group/tag membership as needed after
catalogue events. Child events identify the aggregate parent; parent deletions
are tombstones. Foreign-key cascades from deleting a parent are represented by
the parent delete; clients must remove its children. The feed is global, not
filtered by proposal state, so transitions out of a filter are not lost.

The change ledger begins at migration time; it does not reconstruct historical
events. Sequence allocation is transactional, with one locked counter serializing
writers until commit, which prevents a later commit from overtaking earlier
uncommitted revisions. This introduces write contention and possible deadlocks
under concurrent bulk writers, so test workload and retry failed transactions
before production. Install triggers during a maintenance window, ensure trigger
privileges and transactional tables (InnoDB for MySQL), and take the initial
watermark only after the migration completes. Direct DML is tracked; administrative
DDL/TRUNCATE, disabled triggers, restores or manual ledger edits require a fresh
snapshot. Rotate the epoch when resetting the ledger. Do not manually prune events:
retention/expired-cursor handling beyond an epoch reset is not implemented.
No sensitive field values are recorded in events.

SQLite trigger and pagination/rollback tests are included. Test the MySQL and
PostgreSQL triggers and concurrent committing writers against the actual deployment
before relying on the feed. Timestamp filters are convenient but not a replacement
for this feed.
