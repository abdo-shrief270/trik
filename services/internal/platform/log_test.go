package platform

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"regexp"
	"strings"
	"testing"
)

func TestMessageIDsAreWrittenAsLaravelWritesThem(t *testing.T) {
	raw, err := os.ReadFile("../../../packages/contracts/fixtures/log-message-ids.json")
	if err != nil {
		t.Fatal(err)
	}
	var file struct {
		Key   string
		Cases []struct{ In, Out string }
	}
	if err := json.Unmarshal(raw, &file); err != nil || len(file.Cases) == 0 {
		t.Fatal(err, len(file.Cases))
	}
	t.Setenv("APP_KEY", file.Key)
	for _, c := range file.Cases {
		var out bytes.Buffer
		if n, err := (messageIDs{&out, logKey()}).Write([]byte(c.In)); err != nil || n != len(c.In) || out.String() != c.Out {
			t.Errorf("%q became %q (%d, %v), want %q", c.In, out.String(), n, err, c.Out)
		}
	}
}

func TestNoLogLineHoldsAMessageID(t *testing.T) {
	const id, phone = "wamid.HBgMMjAxMDEyMzQ1Njc4FQIAEhg/+0VCMEM0MzFDMjZB==", "MjAxMDEyMzQ1Njc4" // 201012345678 in base64
	t.Setenv("APP_KEY", "")
	var out bytes.Buffer
	log := slog.New(slog.NewJSONHandler(messageIDs{&out, logKey()}, nil)).With("first", id)
	log.Warn("about "+id, "value", id, "err", fmt.Errorf("refused: %w", errors.New(`{"id":"`+id+`"}`)),
		"list", []string{id}, "raw", json.RawMessage(`{"id":"`+strings.ReplaceAll(id, "/", `\/`)+`"}`), slog.Group("in", "id", id))

	if strings.Contains(out.String(), phone) || !json.Valid(out.Bytes()) {
		t.Fatalf("%s", out.String())
	}
	found := map[string]int{}
	for _, short := range regexp.MustCompile(`wamid_[a-p]{12}`).FindAllString(out.String(), -1) {
		found[short]++
	}
	if len(found) != 1 || !strings.Contains(fmt.Sprint(found), ":7]") {
		t.Fatalf("the same message should have one name, seven times: %v in %s", found, out.String())
	}
}
