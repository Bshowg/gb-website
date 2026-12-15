-- Ribalta — log of AI generations (api/generate.php).
-- Run ONCE in phpMyAdmin with the gianmd_ribalta database selected.
-- Used for the daily limit and to recover a result when the browser's connection drops.

CREATE TABLE ai_generations (
  job           CHAR(32)      NOT NULL,   -- random id chosen by the client
  status        ENUM('running','done','error') NOT NULL DEFAULT 'running',
  script_id     INT UNSIGNED  NULL,       -- the saved script, when done
  error         VARCHAR(255)  NULL,       -- message for the user, on error
  input_tokens  INT UNSIGNED  NOT NULL DEFAULT 0,
  output_tokens INT UNSIGNED  NOT NULL DEFAULT 0,
  created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (job),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
