package writer

import (
	"context"
	"errors"
	"fmt"
	"uuid"

	"github.com/jackc/pgx/v5/pgconn"
	"github.com/jackc/pgx/v5/pgtype"
	"github.com/jackc/pgx/v5/pgxpool"
	"github.com/twmb/franz-go/pkg/kerr"
	"github.com/twmb/franz-go/pkg/kgo"
)

// Postgres is a shard's database, as the role trik_ingest: it can call these functions and nothing else.
type Postgres struct{ Pool *pgxpool.Pool }

func (p Postgres) Numbers(ctx context.Context, ids []string) (map[string]Route, error) {
	all, err := p.routes(ctx, `select k.id, r.workspace_id, r.number_id from unnest($1::varchar[]) as k (id) cross join lateral whatsapp_webhook_route_trik_app(k.id) as r`, ids)
	one := make(map[string]Route, len(all))
	for id, routes := range all {
		one[id] = routes[0]
	}
	return one, err
}

func (p Postgres) Accounts(ctx context.Context, ids []string) (map[string][]Route, error) {
	return p.routes(ctx, `select k.id, r.workspace_id, r.number_id from unnest($1::varchar[]) as k (id) cross join lateral whatsapp_webhook_route_trik_waba(k.id) as r`, ids)
}

func (p Postgres) routes(ctx context.Context, sql string, ids []string) (map[string][]Route, error) {
	rows, err := p.Pool.Query(ctx, sql, ids)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	found := map[string][]Route{}
	for rows.Next() {
		var id string
		var workspace, number pgtype.UUID
		if err := rows.Scan(&id, &workspace, &number); err != nil {
			return nil, err
		}
		found[id] = append(found[id], Route{uuid.UUID(workspace.Bytes), uuid.UUID(number.Bytes)})
	}
	return found, rows.Err()
}

func (p Postgres) Store(ctx context.Context, rows []Row, onlyStatuses bool) ([]string, error) {
	n := len(rows)
	ids, workspaces, numbers := make([]pgtype.UUID, n), make([]pgtype.UUID, n), make([]pgtype.UUID, n)
	received, payloads := make([]pgtype.Timestamptz, n), make([]string, n)
	for i, r := range rows {
		ids[i] = pgtype.UUID{Bytes: r.ID, Valid: true}
		workspaces[i] = pgtype.UUID{Bytes: r.Route.Workspace, Valid: true}
		numbers[i] = pgtype.UUID{Bytes: r.Route.Number, Valid: true}
		received[i] = pgtype.Timestamptz{Time: r.At, Valid: true}
		payloads[i] = string(r.Value)
	}
	var outcomes []string
	// one statement, so one transaction: it is committed when Scan gives no error
	err := p.Pool.QueryRow(ctx, `select whatsapp_ingest_store($1::uuid[], $2::uuid[], $3::uuid[], $4::timestamptz[], $5::text[], $6)`,
		ids, workspaces, numbers, received, payloads, onlyStatuses).Scan(&outcomes)
	if err == nil && len(outcomes) != n {
		return nil, fmt.Errorf("%d answers for %d rows", len(outcomes), n)
	}
	return outcomes, err
}

// Ready fails when the database is away, and when the role may not call the function (the migration ran before the role
// was made: docs/runbooks/database-roles.md).
func (p Postgres) Ready(ctx context.Context) error {
	var allowed bool
	err := p.Pool.QueryRow(ctx, `select has_function_privilege('whatsapp_ingest_store(uuid[], uuid[], uuid[], timestamptz[], text[], boolean)', 'execute')`).Scan(&allowed)
	if err == nil && !allowed {
		return errors.New("no right to call whatsapp_ingest_store")
	}
	return err
}

// recordsFault: the database answered, and what it refuses is the data itself (class 22: not JSON to it, a number too
// large…; 23: a constraint; 54: a limit). Everything else, a missing function or right too, may pass: try again.
func recordsFault(err error) bool {
	var pg *pgconn.PgError
	if !errors.As(err, &pg) || len(pg.Code) != 5 {
		return false
	}
	switch pg.Code[:2] {
	case "22", "23", "54":
		return true
	}
	return false
}

// reason is an error without its text: PostgreSQL quotes the customer's message in it.
func reason(err error) string {
	var pg *pgconn.PgError
	var kafka *kerr.Error
	switch {
	case errors.As(err, &pg):
		return "sqlstate_" + pg.Code
	case errors.As(err, &kafka):
		return kafka.Message
	case errors.Is(err, context.DeadlineExceeded), errors.Is(err, kgo.ErrRecordTimeout):
		return "timeout"
	}
	return "not_reachable"
}
