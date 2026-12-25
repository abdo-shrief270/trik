package platform

import (
	"os"
	"regexp"
	"strconv"
	"strings"
)

// Where the shards' databases are (ADR 0015) is written in two ways, because the services need two things.

// ShardList reads DATABASE_URLS: every shard's address, separated by spaces, for a service that asks them all.
func (e *Env) ShardList() []string { return strings.Fields(e.Required("DATABASE_URLS")) }

var shardKey = regexp.MustCompile(`^DATABASE_URL_SHARD_(\d{1,4})$`)

// Shards reads an address per shard id, for a service whose records name their shard: DATABASE_URL is shard 1's, another
// shard's is DATABASE_URL_SHARD_<id>.
func (e *Env) Shards() map[int]string {
	out := map[int]string{1: e.Required("DATABASE_URL")}
	for _, pair := range os.Environ() {
		name, _, _ := strings.Cut(pair, "=")
		if m := shardKey.FindStringSubmatch(name); m != nil {
			if id, _ := strconv.Atoi(m[1]); e.Str(name, "") != "" {
				out[id] = e.Str(name, "")
			}
		}
	}
	return out
}
