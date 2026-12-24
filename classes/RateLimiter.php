<?php

/**
 * Slows down password guessing. Failed logins are counted in small files in
 * the system temp directory, so no extra table or service is needed.
 */
class RateLimiter
{
    private string $dir;
    private string $secret;
    private int $window;

    public function __construct(string $secret, int $windowSeconds)
    {
        $this->secret = $secret;
        $this->window = max(1, $windowSeconds);
        $this->dir = sys_get_temp_dir() . '/mysql-jsonify-' . substr(hash('sha256', $secret), 0, 16);
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            error_log('[MySQL-JSONify] Login limiter cannot write to ' . $this->dir);
        }
    }

    /**
     * Record an attempt up front (so parallel requests cannot slip through).
     * Returns 0 when allowed, otherwise the number of seconds to wait.
     */
    public function hit(string $key, int $max): int
    {
        $wait = 0;
        $this->update($key, function (array $times) use ($max, &$wait) {
            if (count($times) >= $max) {
                $wait = max(1, $times[0] + $this->window - time());
                return $times;
            }
            $times[] = time();
            return $times;
        });
        return $wait;
    }

    /** Take back the latest attempt after a successful login. */
    public function undo(string $key): void
    {
        $this->update($key, function (array $times) {
            array_pop($times);
            return $times;
        });
    }

    public function clear(string $key): void
    {
        $this->update($key, function () {
            return array();
        });
    }

    private function update(string $key, callable $change): void
    {
        $file = $this->dir . '/' . hash_hmac('sha256', $key, $this->secret);
        $handle = @fopen($file, 'c+');
        if (!$handle) {
            return;
        }
        flock($handle, LOCK_EX);
        $times = json_decode((string)stream_get_contents($handle), true);
        $since = time() - $this->window;
        $times = array_values(array_filter(is_array($times) ? $times : array(), function ($t) use ($since) {
            return is_int($t) && $t > $since;
        }));
        $times = $change($times);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($times));
        flock($handle, LOCK_UN);
        fclose($handle);

        if (random_int(1, 200) === 1) { // occasional clean-up
            foreach (glob($this->dir . '/*') ?: array() as $old) {
                if (@filemtime($old) < $since) {
                    @unlink($old);
                }
            }
        }
    }
}
