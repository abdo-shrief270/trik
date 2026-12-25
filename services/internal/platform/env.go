// Package platform holds what every Trik Go service shares: settings, logs, health, metrics, Redpanda and PostgreSQL.
package platform

import (
	"fmt"
	"os"
	"strconv"
	"strings"
	"time"
)

// Env reads settings and remembers what is wrong, so a service names every bad setting at once and doesn't start.
// A secret's value never ends up in an error.
type Env struct{ problems []string }

func (e *Env) Str(key, fallback string) string {
	if v := strings.TrimSpace(os.Getenv(key)); v != "" {
		return v
	}
	return fallback
}

func (e *Env) Required(key string) string {
	v := e.Str(key, "")
	if v == "" {
		e.problems = append(e.problems, key+" is not set")
	}
	return v
}

func (e *Env) Int(key string, fallback, least, most int) int {
	raw := e.Str(key, "")
	if raw == "" {
		return fallback
	}
	n, err := strconv.Atoi(raw)
	if err != nil || n < least || n > most {
		e.problems = append(e.problems, fmt.Sprintf("%s must be a number from %d to %d", key, least, most))
		return fallback
	}
	return n
}

func (e *Env) Duration(key string, fallback time.Duration) time.Duration {
	raw := e.Str(key, "")
	if raw == "" {
		return fallback
	}
	d, err := time.ParseDuration(raw)
	if err != nil || d <= 0 {
		e.problems = append(e.problems, key+" must be a duration such as 500ms or 5s")
		return fallback
	}
	return d
}

// Check adds a problem with a setting that the service read itself.
func (e *Env) Check(key string, ok bool, problem string) {
	if !ok {
		e.problems = append(e.problems, key+" "+problem)
	}
}

func (e *Env) Err() error {
	if len(e.problems) == 0 {
		return nil
	}
	return fmt.Errorf("settings: %s", strings.Join(e.problems, "; "))
}
