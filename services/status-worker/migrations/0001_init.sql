-- The status page's history (#441). D1 (SQLite).
--
-- minute_state: each component's state for each minute the Cron Trigger ran (kept 7 days).
-- daily: per component and Cairo day, how many minutes were in each state (kept 400 days): the 90-day bars.
-- snapshot: the last /v1/status the API answered, so incidents still show when the API is down.
-- incidents: every incident and maintenance the API has published, kept after they leave /v1/status (history).

create table minute_state (
    component text not null,
    minute integer not null,           -- unix time / 60
    state text not null check (state in ('operational', 'maintenance', 'degraded', 'outage')),
    primary key (component, minute)
);
create index minute_state_minute on minute_state (minute);

create table daily (
    component text not null,
    day text not null,                 -- YYYY-MM-DD in Africa/Cairo
    operational integer not null default 0,
    maintenance integer not null default 0,
    degraded integer not null default 0,
    outage integer not null default 0,
    primary key (component, day)
);

create table snapshot (
    key text primary key,
    json text not null,
    fetched_at integer not null        -- unix seconds
);

create table incidents (
    id text primary key,
    started_at text not null,
    json text not null
);
create index incidents_started on incidents (started_at);
