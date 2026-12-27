CREATE TABLE IF NOT EXISTS socle.core_access_history (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    actor_id integer NOT NULL,
    action varchar(32) NOT NULL,
    target_id integer NOT NULL,
    project_code varchar(64),
    before_state jsonb,
    after_state jsonb,
    created_at timestamp(0) NOT NULL DEFAULT clock_timestamp()
);
