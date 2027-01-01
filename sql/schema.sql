-- MySQL 8 / MariaDB. utf8mb4_unicode_ci keeps collection and key lookups case-insensitive.
-- The collections tree on the media volume is not in this database. Deleting a row
-- does not, by itself, remove a file in a collection.

CREATE TABLE IF NOT EXISTS jobs (
  id CHAR(64) NOT NULL PRIMARY KEY,
  title TEXT NOT NULL,
  description TEXT NULL,
  tags TEXT NULL,
  original_name TEXT NOT NULL,
  source_path TEXT NOT NULL,
  source_bytes BIGINT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'queued',
  stage VARCHAR(16) NOT NULL DEFAULT 'queued',
  progress DOUBLE NOT NULL DEFAULT 0,
  duration DOUBLE NULL,
  captions TINYINT NOT NULL DEFAULT 1,
  caption_prompt TEXT NULL,
  caption_replacements TEXT NULL,
  caption_sha256 CHAR(64) NULL,
  captions_update_at DATETIME NULL,
  -- The collection that created this job. Set on insert and left alone after that.
  -- No foreign key: deleting a collection must not clear this and let a later
  -- upload take the job.
  owner_collection VARCHAR(64) NOT NULL,
  error TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  views INT NOT NULL DEFAULT 0,
  last_viewed_at DATETIME NULL,
  CONSTRAINT jobs_status CHECK (status IN ('queued','processing','completed','failed')),
  KEY jobs_status_created (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A collection plus a logical key points at one video. job_id is the video
-- playing now. next_job_id is a replacement that is still encoding. When that
-- job finishes, and next_job_id still names it, the key moves. A finished key
-- keeps playing the current video until then. The previous file stays
-- addressable by its hash.
CREATE TABLE IF NOT EXISTS placements (
  collection VARCHAR(64) NOT NULL,
  logical_key VARCHAR(255) NOT NULL,
  job_id CHAR(64) NOT NULL,
  next_job_id CHAR(64) NULL,
  -- Null until this key publishes its own captions. Until then the player
  -- uses the job captions, so existing videos keep the tracks they already have.
  caption_sha256 CHAR(64) NULL,
  captions_update_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (collection, logical_key),
  KEY placements_job (job_id),
  KEY placements_next_job (next_job_id),
  CONSTRAINT placements_job FOREIGN KEY (job_id) REFERENCES jobs (id) ON DELETE CASCADE,
  CONSTRAINT placements_next_job FOREIGN KEY (next_job_id) REFERENCES jobs (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  google_sub VARCHAR(255) NOT NULL,
  email VARCHAR(255) NOT NULL,
  name VARCHAR(255) NOT NULL DEFAULT '',
  is_super TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY users_google_sub (google_sub),
  KEY users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A person asks for a collection name. A superuser approves it. The slug is
-- stored with the spelling they asked for; comparison is case-insensitive.
CREATE TABLE IF NOT EXISTS applications (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  slug VARCHAR(64) NOT NULL,
  note TEXT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at DATETIME NULL,
  CONSTRAINT applications_status CHECK (status IN ('pending','approved','rejected')),
  CONSTRAINT applications_user FOREIGN KEY (user_id) REFERENCES users (id),
  KEY applications_pending (status, created_at),
  KEY applications_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Exists only after approval. owner_id is the applicant, who always remains an administrator.
CREATE TABLE IF NOT EXISTS collections (
  slug VARCHAR(64) NOT NULL PRIMARY KEY,
  owner_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT collections_owner FOREIGN KEY (owner_id) REFERENCES users (id),
  KEY collections_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Everyone who may upload and manage the collection. The owner is the first row.
CREATE TABLE IF NOT EXISTS collection_admins (
  slug VARCHAR(64) NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (slug, user_id),
  CONSTRAINT collection_admins_collection FOREIGN KEY (slug) REFERENCES collections (slug),
  CONSTRAINT collection_admins_user FOREIGN KEY (user_id) REFERENCES users (id),
  KEY collection_admins_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
