CREATE TABLE IF NOT EXISTS booking_work_days (
    id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    quotation_id BIGINT UNSIGNED NULL,
    version_key BIGINT UNSIGNED AS (COALESCE(quotation_id,0)) PERSISTENT,
    scheduled_at DATETIME NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL CHECK (duration_minutes BETWEEN 1 AND 480),
    travel_id BIGINT UNSIGNED NULL,
    progress_notes VARCHAR(1000) NULL,
    completed_at DATETIME NULL,
    UNIQUE KEY work_day_version (booking_id,version_key,scheduled_at),
    KEY work_day_window (scheduled_at,booking_id),
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (quotation_id,booking_id) REFERENCES booking_quotations(id,booking_id) ON DELETE CASCADE,
    FOREIGN KEY (travel_id) REFERENCES booking_travel_authorizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
