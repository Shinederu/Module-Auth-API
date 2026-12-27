CREATE TABLE IF NOT EXISTS core_access_history (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_id INT NOT NULL,
    action VARCHAR(32) NOT NULL,
    target_id INT NOT NULL,
    project_code VARCHAR(64),
    before_state JSON,
    after_state JSON,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
