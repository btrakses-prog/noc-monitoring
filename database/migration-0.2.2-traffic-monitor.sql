-- Jalankan sekali pada database MikroTik NOC yang sudah terpasang
CREATE TABLE IF NOT EXISTS traffic_samples (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 router_id BIGINT UNSIGNED NOT NULL,
 interface_name VARCHAR(120) NOT NULL,
 rx_bps BIGINT UNSIGNED NOT NULL DEFAULT 0,
 tx_bps BIGINT UNSIGNED NOT NULL DEFAULT 0,
 sampled_at DATETIME NOT NULL,
 INDEX idx_traffic_router_interface_time(router_id,interface_name,sampled_at),
 FOREIGN KEY (router_id) REFERENCES routers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
