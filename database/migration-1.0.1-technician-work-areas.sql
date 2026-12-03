-- MikroTik NOC 1.0.1: multiple technician work areas sourced from router locations.
CREATE TABLE IF NOT EXISTS technician_work_areas (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 technician_id BIGINT UNSIGNED NOT NULL,
 area_name VARCHAR(190) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_technician_area (technician_id, area_name),
 CONSTRAINT fk_technician_work_area FOREIGN KEY (technician_id)
   REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Preserve a legacy single area when it exactly matches a current MikroTik location.
INSERT IGNORE INTO technician_work_areas (technician_id, area_name)
SELECT t.id, TRIM(t.area)
FROM technicians t
INNER JOIN routers r ON TRIM(r.location) = TRIM(t.area)
WHERE TRIM(COALESCE(t.area, '')) <> ''
  AND TRIM(COALESCE(r.location, '')) <> '';
