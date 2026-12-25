package scoring

import (
	"fmt"
	"strconv"
	"strings"
	"time"
)

type redisWindows struct {
	client *redisClient
}

func openRedisWindows(addr, password string) (*redisWindows, error) {
	client, err := dialRedis(addr, password)
	if err != nil {
		return nil, err
	}
	return &redisWindows{client: client}, nil
}

func (w *redisWindows) hitIP(ip string, now time.Time, window time.Duration) (int, error) {
	key := "payflow:risk:ip:" + ip
	member := strconv.FormatInt(now.UnixNano(), 10)
	cutoff := strconv.FormatInt(now.Add(-window).UnixNano(), 10)
	if _, err := w.client.Do("ZADD", key, member, member); err != nil {
		return 0, err
	}
	if _, err := w.client.Do("ZREMRANGEBYSCORE", key, "-inf", cutoff); err != nil {
		return 0, err
	}
	if _, err := w.client.Do("PEXPIRE", key, strconv.FormatInt(window.Milliseconds()+1000, 10)); err != nil {
		return 0, err
	}
	count, err := w.client.Do("ZCARD", key)
	if err != nil {
		return 0, err
	}
	return int(redisInt(count)), nil
}

func (w *redisWindows) seenFingerprint(key string, now time.Time, window time.Duration) (bool, error) {
	redisKey := "payflow:risk:fp:" + key
	ok, err := w.client.Do("SET", redisKey, strconv.FormatInt(now.UnixNano(), 10), "NX", "PX", strconv.FormatInt(window.Milliseconds(), 10))
	if err != nil {
		return false, err
	}
	return redisString(ok) != "OK", nil
}

func redisAddrFromEnv(getenv func(string) string) string {
	host := strings.TrimSpace(getenv("REDIS_HOST"))
	if host == "" {
		return ""
	}
	port := strings.TrimSpace(getenv("REDIS_PORT"))
	if port == "" {
		port = "6379"
	}
	if strings.Contains(host, ":") {
		return host
	}
	return fmt.Sprintf("%s:%s", host, port)
}
