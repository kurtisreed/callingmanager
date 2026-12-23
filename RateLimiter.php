<?php
/**
 * Rate Limiter Class
 * Prevents brute force attacks by limiting authentication attempts
 */

class RateLimiter {
    private $conn;
    private $max_attempts;
    private $window_minutes;
    private $lockout_minutes;
    
    /**
     * Initialize rate limiter
     * 
     * @param mysqli $connection Database connection
     * @param int $max_attempts Maximum attempts allowed in time window
     * @param int $window_minutes Time window in minutes for counting attempts
     * @param int $lockout_minutes How long to lock out after max attempts reached
     */
    public function __construct($connection, $max_attempts = 5, $window_minutes = 15, $lockout_minutes = 30) {
        $this->conn = $connection;
        $this->max_attempts = $max_attempts;
        $this->window_minutes = $window_minutes;
        $this->lockout_minutes = $lockout_minutes;
        
        $this->createTableIfNotExists();
    }
    
    /**
     * Create the login_attempts table if it doesn't exist
     */
    private function createTableIfNotExists() {
        $sql = "CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ip_address VARCHAR(45) NOT NULL,
            user_agent TEXT,
            attempt_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            success BOOLEAN DEFAULT FALSE,
            INDEX idx_ip_time (ip_address, attempt_time),
            INDEX idx_attempt_time (attempt_time)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        if (!$this->conn->query($sql)) {
            error_log("Failed to create login_attempts table: " . $this->conn->error);
            throw new Exception("Database setup failed");
        }
    }
    
    /**
     * Check if IP address is currently rate limited
     * 
     * @param string $ip_address IP address to check
     * @return array ['blocked' => bool, 'remaining_lockout' => int, 'attempts_left' => int]
     */
    public function checkRateLimit($ip_address) {
        $this->cleanupOldAttempts();

        // Locked out: max_attempts failures within the lockout period.
        $lockout = $this->recentFailures($ip_address, $this->lockout_minutes);
        if ($lockout['count'] >= $this->max_attempts && $lockout['lockout_remaining'] > 0) {
            return [
                'blocked' => true,
                'remaining_lockout' => $lockout['lockout_remaining'],
                'attempts_left' => 0
            ];
        }

        // Otherwise, how many failures are left within the current window.
        $attempts_made = $this->recentFailures($ip_address, $this->window_minutes)['count'];
        $attempts_left = max(0, $this->max_attempts - $attempts_made);

        return [
            'blocked' => $attempts_left <= 0,
            'remaining_lockout' => 0,
            'attempts_left' => $attempts_left
        ];
    }

    /**
     * Failed attempts from this IP in the last $minutes, ignoring any before
     * its most recent successful login (that's what resetAttempts() records),
     * plus seconds left in the lockout counted from the latest failure.
     *
     * All time arithmetic is done by MySQL, against the same clock that
     * stamped attempt_time: PHP's timezone can differ from the database's,
     * which used to shift these cutoffs by hours.
     */
    private function recentFailures($ip_address, $minutes) {
        $sql = "SELECT COUNT(*) AS cnt,
                       GREATEST(0, IFNULL(TIMESTAMPDIFF(SECOND, NOW(), MAX(attempt_time) + INTERVAL ? MINUTE), 0)) AS remaining
                FROM login_attempts
                WHERE ip_address = ?
                  AND success = FALSE
                  AND attempt_time > NOW() - INTERVAL ? MINUTE
                  AND id > (SELECT IFNULL(MAX(id), 0) FROM login_attempts
                            WHERE ip_address = ? AND success = TRUE)";
        $stmt = $this->conn->prepare($sql);
        $lockout = (int) $this->lockout_minutes;
        $window = (int) $minutes;
        $stmt->bind_param("isis", $lockout, $ip_address, $window, $ip_address);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return ['count' => (int) $row['cnt'], 'lockout_remaining' => (int) $row['remaining']];
    }
    
    /**
     * Record a login attempt
     * 
     * @param string $ip_address IP address making the attempt
     * @param string $user_agent User agent string
     * @param bool $success Whether the login was successful
     * @return bool Success of recording the attempt
     */
    public function recordAttempt($ip_address, $user_agent, $success = false) {
        $sql = "INSERT INTO login_attempts (ip_address, user_agent, success) VALUES (?, ?, ?)";
        
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("ssi", $ip_address, $user_agent, $success);
        
        $result = $stmt->execute();
        
        if (!$result) {
            error_log("Failed to record login attempt: " . $this->conn->error);
        }
        
        return $result;
    }
    
    /**
     * Reset attempts for an IP (useful after successful login)
     * 
     * @param string $ip_address IP address to reset
     * @return bool Success of reset
     */
    public function resetAttempts($ip_address) {
        // We don't delete records (for auditing), but mark a successful login
        return $this->recordAttempt($ip_address, $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', true);
    }
    
    /**
     * Clean up old login attempts (older than lockout period)
     * This helps keep the table size manageable
     */
    private function cleanupOldAttempts() {
        // Keep records for 7 days for auditing purposes
        $this->conn->query("DELETE FROM login_attempts WHERE attempt_time < NOW() - INTERVAL 7 DAY");
    }
    
    /**
     * Get statistics about login attempts for monitoring
     * 
     * @param int $hours How many hours back to analyze
     * @return array Statistics array
     */
    public function getStats($hours = 24) {
        $hours = (int) $hours;

        $sql = "SELECT 
                    COUNT(*) as total_attempts,
                    SUM(CASE WHEN success = TRUE THEN 1 ELSE 0 END) as successful_attempts,
                    SUM(CASE WHEN success = FALSE THEN 1 ELSE 0 END) as failed_attempts,
                    COUNT(DISTINCT ip_address) as unique_ips
                FROM login_attempts 
                WHERE attempt_time > NOW() - INTERVAL ? HOUR";
        
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $hours);
        $stmt->execute();
        
        return $stmt->get_result()->fetch_assoc();
    }
    
    /**
     * Get list of currently blocked IPs
     * 
     * @return array List of blocked IP addresses with details
     */
    public function getBlockedIPs() {
        $sql = "SELECT
                    ip_address,
                    COUNT(*) as failed_count,
                    MAX(attempt_time) as last_attempt,
                    MIN(attempt_time) as first_attempt,
                    MAX(attempt_time) + INTERVAL ? MINUTE AS lockout_expires,
                    TIMESTAMPDIFF(SECOND, NOW(), MAX(attempt_time) + INTERVAL ? MINUTE) AS remaining_seconds
                FROM login_attempts la
                WHERE attempt_time > NOW() - INTERVAL ? MINUTE
                AND success = FALSE
                AND id > (SELECT IFNULL(MAX(s.id), 0) FROM login_attempts s
                          WHERE s.ip_address = la.ip_address AND s.success = TRUE)
                GROUP BY ip_address
                HAVING failed_count >= ? AND remaining_seconds > 0
                ORDER BY last_attempt DESC";

        $minutes = (int) $this->lockout_minutes;
        $max = (int) $this->max_attempts;
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("iiii", $minutes, $minutes, $minutes, $max);
        $stmt->execute();

        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}
?>