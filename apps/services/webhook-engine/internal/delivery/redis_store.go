package delivery

import (
	"encoding/json"
	"errors"
	"fmt"
	"strconv"
	"strings"
	"time"
)

const (
	redisRecPrefix = "payflow:wh:rec:"
	redisEpPrefix  = "payflow:wh:ep:"
	redisDueKey    = "payflow:wh:due"
	redisDLQKey    = "payflow:wh:dlq"
	redisLockKey   = "payflow:wh:claim"
)

type redisStore struct {
	client   *redisClient
	key      []byte
	previous []byte
}

// OpenRedisStore shares encrypted webhook state across engine instances.
func OpenRedisStore(addr, password string, key, previous []byte) (Store, error) {
	if err := validateStateKey(string(key)); err != nil {
		return nil, err
	}
	if len(previous) > 0 {
		if err := validateStateKey(string(previous)); err != nil {
			return nil, ErrStateKeyPreviousInvalid
		}
	}
	client, err := dialRedis(addr, password)
	if err != nil {
		return nil, err
	}
	return &redisStore{client: client, key: key, previous: previous}, nil
}

func (s *redisStore) Claim(rec Record) (Record, bool, error) {
	payload, err := s.encode(rec)
	if err != nil {
		return Record{}, false, err
	}
	ok, err := s.client.Do("SET", redisRecPrefix+rec.EventID, payload, "NX")
	if err != nil {
		return Record{}, false, err
	}
	if redisString(ok) != "OK" {
		existing, found, err := s.Get(rec.EventID)
		return existing, false, errIfMissing(found, err)
	}
	if err := s.index(rec); err != nil {
		return Record{}, false, err
	}
	return rec.clone(), true, nil
}

func (s *redisStore) Get(eventID string) (Record, bool, error) {
	raw, err := s.client.Do("GET", redisRecPrefix+eventID)
	if err != nil {
		return Record{}, false, err
	}
	if raw == nil {
		return Record{}, false, nil
	}
	rec, err := s.decodeRecord(redisString(raw))
	if err != nil {
		return Record{}, false, err
	}
	return rec, true, nil
}

func (s *redisStore) ClaimDue(now time.Time, lease time.Duration, owner string) (Record, bool, error) {
	locked, err := s.client.Do("SET", redisLockKey, owner, "NX", "PX", "2000")
	if err != nil {
		return Record{}, false, err
	}
	if redisString(locked) != "OK" {
		return Record{}, false, nil
	}
	defer func() { _, _ = s.client.Do("DEL", redisLockKey) }()

	ids, err := s.client.Do("ZRANGEBYSCORE", redisDueKey, "-inf", strconv.FormatInt(now.UnixNano(), 10), "LIMIT", "0", "20")
	if err != nil {
		return Record{}, false, err
	}
	list, _ := ids.([]any)
	for _, item := range list {
		eventID := redisString(item)
		rec, found, err := s.Get(eventID)
		if err != nil {
			return Record{}, false, err
		}
		if !found || !rec.due(now) {
			if found && rec.terminal() {
				_, _ = s.client.Do("ZREM", redisDueKey, eventID)
			}
			continue
		}
		rec.Status = StatusInFlight
		rec.LeaseOwner = owner
		rec.LeaseUntil = now.Add(lease)
		rec.UpdatedAt = now
		if err := s.Save(rec); err != nil {
			return Record{}, false, err
		}
		return rec, true, nil
	}
	return Record{}, false, nil
}

func (s *redisStore) Save(rec Record) error {
	payload, err := s.encode(rec)
	if err != nil {
		return err
	}
	if _, err := s.client.Do("SET", redisRecPrefix+rec.EventID, payload); err != nil {
		return err
	}
	return s.index(rec)
}

func (s *redisStore) ListDLQ() ([]Record, error) {
	ids, err := s.client.Do("SMEMBERS", redisDLQKey)
	if err != nil {
		return nil, err
	}
	list, _ := ids.([]any)
	out := make([]Record, 0, len(list))
	for _, item := range list {
		rec, found, err := s.Get(redisString(item))
		if err != nil {
			return nil, err
		}
		if found && rec.Status == StatusDeadLettered {
			out = append(out, rec)
		}
	}
	return out, nil
}

func (s *redisStore) BeginReplay(eventID string, now time.Time) (Record, error) {
	rec, found, err := s.Get(eventID)
	if err != nil {
		return Record{}, err
	}
	if !found || rec.Status != StatusDeadLettered {
		return Record{}, ErrDLQEventNotFound
	}
	rec.ReplayCount++
	rec.Status = StatusPending
	rec.NextRetryAt = now
	rec.LeaseUntil = time.Time{}
	rec.LeaseOwner = ""
	rec.UpdatedAt = now
	if err := s.Save(rec); err != nil {
		return Record{}, err
	}
	return rec, nil
}

func (s *redisStore) PutEndpoint(ep Endpoint) error {
	payload, err := s.encode(ep)
	if err != nil {
		return err
	}
	_, err = s.client.Do("SET", redisEpPrefix+ep.ID, payload)
	return err
}

func (s *redisStore) GetEndpoint(id string) (Endpoint, bool, error) {
	raw, err := s.client.Do("GET", redisEpPrefix+id)
	if err != nil {
		return Endpoint{}, false, err
	}
	if raw == nil {
		return Endpoint{}, false, nil
	}
	plain, err := s.decrypt(redisString(raw))
	if err != nil {
		return Endpoint{}, false, err
	}
	var ep Endpoint
	if err := json.Unmarshal(plain, &ep); err != nil {
		return Endpoint{}, false, err
	}
	return ep, true, nil
}

func (s *redisStore) Close() error {
	return s.client.Close()
}

func (s *redisStore) index(rec Record) error {
	if rec.due(rec.UpdatedAt) || rec.Status == StatusPending || rec.Status == StatusRetryScheduled || rec.Status == StatusInFlight {
		score := rec.NextRetryAt
		if rec.Status == StatusInFlight && !rec.LeaseUntil.IsZero() {
			score = rec.LeaseUntil
		}
		if score.IsZero() {
			score = rec.UpdatedAt
		}
		if _, err := s.client.Do("ZADD", redisDueKey, strconv.FormatInt(score.UnixNano(), 10), rec.EventID); err != nil {
			return err
		}
	} else {
		if _, err := s.client.Do("ZREM", redisDueKey, rec.EventID); err != nil {
			return err
		}
	}
	if rec.Status == StatusDeadLettered {
		_, err := s.client.Do("SADD", redisDLQKey, rec.EventID)
		return err
	}
	_, err := s.client.Do("SREM", redisDLQKey, rec.EventID)
	return err
}

func (s *redisStore) encode(v any) (string, error) {
	plain, err := json.Marshal(v)
	if err != nil {
		return "", err
	}
	sealed, err := sealSnapshot(s.key, plain)
	if err != nil {
		return "", err
	}
	return string(sealed), nil
}

func (s *redisStore) decodeRecord(raw string) (Record, error) {
	plain, err := s.decrypt(raw)
	if err != nil {
		return Record{}, err
	}
	var rec Record
	if err := json.Unmarshal(plain, &rec); err != nil {
		return Record{}, err
	}
	return rec.clone(), nil
}

func (s *redisStore) decrypt(raw string) ([]byte, error) {
	return decodeSnapshot([]byte(raw), s.key, s.previous)
}

func errIfMissing(found bool, err error) error {
	if err != nil {
		return err
	}
	if !found {
		return errors.New("webhook record disappeared after claim conflict")
	}
	return nil
}

func redisAddrFromEnv(getenv func(string) string) string {
	if url := strings.TrimSpace(getenv("REDIS_URL")); url != "" {
		return strings.TrimPrefix(strings.TrimPrefix(url, "redis://"), "rediss://")
	}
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
