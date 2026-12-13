-- Schéma de départ NEXORA (MySQL 8+ / InnoDB)
-- À exécuter une seule fois dans la base utilisée par db_connect.php.
-- Si tu as déjà créé ces tables, ne réexécute pas ce script sans vérifier les structures.

CREATE TABLE IF NOT EXISTS nexora_tests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    test_name VARCHAR(150) NOT NULL,
    default_start_time INT UNSIGNED NOT NULL DEFAULT 1000,
    default_timeout INT UNSIGNED NOT NULL DEFAULT 3000,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_nexora_tests_name (test_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nexora_colors (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    test_id BIGINT UNSIGNED NOT NULL,
    color_id INT UNSIGNED NOT NULL,
    r TINYINT UNSIGNED NOT NULL,
    g TINYINT UNSIGNED NOT NULL,
    b TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_nexora_color (test_id, color_id),
    CONSTRAINT fk_nexora_colors_test FOREIGN KEY (test_id)
        REFERENCES nexora_tests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nexora_modules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    test_id BIGINT UNSIGNED NOT NULL,
    module_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_nexora_module (test_id, module_id),
    CONSTRAINT fk_nexora_modules_test FOREIGN KEY (test_id)
        REFERENCES nexora_tests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nexora_sequences (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    test_id BIGINT UNSIGNED NOT NULL,
    sequence_number INT UNSIGNED NOT NULL,
    start_time INT UNSIGNED NOT NULL,
    timeout INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_nexora_sequence (test_id, sequence_number),
    CONSTRAINT fk_nexora_sequences_test FOREIGN KEY (test_id)
        REFERENCES nexora_tests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nexora_sequence_modules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sequence_id BIGINT UNSIGNED NOT NULL,
    module_id INT UNSIGNED NOT NULL,
    color_id INT UNSIGNED NULL,
    goodAns TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_nexora_sequence_module (sequence_id, module_id),
    CONSTRAINT fk_nexora_sequence_modules_sequence FOREIGN KEY (sequence_id)
        REFERENCES nexora_sequences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
