# Incremental GraphQL acquisition (withdrawn)

The experimental database-trigger change feed has been removed. The GraphQL
fields `changeWatermark`, `proposalChanges`, and `referenceChanges` are
no longer exposed, and the MCP adapter discovers only the remaining queries.

The pending migration `20261223120000 CreateCapsChangeFeed` is now a no-op.
A follow-up migration `20261223140000 RemoveCapsChangeFeed` removes only the
experiment's explicitly named triggers/functions and the
`caps_change_events` and `caps_change_sequence` tables, including on
installations whose earlier migration failed partway through. No student
records, proposals, forms, comments, opinions or other business tables are
deleted. Previous change-feed cursors and event history are discarded.

As with other schema changes, stop writers and back up the database before
upgrading. Existing triggers can be removed with the ordinary MySQL TRIGGER
privilege and ledger tables with DROP privileges; no CREATE TRIGGER, SUPER
privilege, server-wide configuration change or disabled binary logging is
needed. If a database administrator created triggers with credentials that
the CAPS migration account cannot remove, the administrator must remove
those triggers first; the cleanup deliberately does not drop the ledger
tables after a trigger removal error.

Ordinary record queries and their ID pagination remain available. Clients
can filter proposals on `modifiedSince`/`modifiedBefore` and other dates,
but those filters are **not a complete synchronization mechanism**: they
may miss changes to comments, opinions, associated catalogue data and
deleted records. Use periodic full scans and ID reconciliation if completeness
is required. A future incremental mechanism can be designed independently.
