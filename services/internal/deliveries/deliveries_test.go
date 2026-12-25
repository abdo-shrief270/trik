package deliveries

import (
	"encoding/json"
	"os"
	"strings"
	"testing"
	"time"
	"uuid"
)

type fixture struct {
	Deliveries []struct {
		Name       string
		Body       string
		BodyBase64 []byte `json:"body_base64"`
		Parts      []struct{ For, JSON string }
	}
}

// The same file runs through Laravel's own endpoint in MetaWebhookFixtureTest.php.
func TestSplitDoesWhatLaravelDoes(t *testing.T) {
	raw, err := os.ReadFile("../../../packages/contracts/fixtures/meta-webhook.json")
	if err != nil {
		t.Fatal(err)
	}
	var f fixture
	if err := json.Unmarshal(raw, &f); err != nil || len(f.Deliveries) < 30 {
		t.Fatalf("%d deliveries, %v", len(f.Deliveries), err)
	}
	for _, d := range f.Deliveries {
		t.Run(d.Name, func(t *testing.T) {
			body := []byte(d.Body)
			if d.BodyBase64 != nil {
				body = d.BodyBase64
			}
			parts, err := Split(body, 1<<20)
			if err != nil || len(parts) != len(d.Parts) {
				t.Fatalf("%d parts, %d expected, %v", len(parts), len(d.Parts), err)
			}
			for i, want := range d.Parts {
				if parts[i].Key != want.For || string(parts[i].Value) != want.JSON {
					t.Errorf("part %d\n got %q %s\nwant %q %s", i, parts[i].Key, parts[i].Value, want.For, want.JSON)
				}
			}
		})
	}
}

// Laravel decides the same for a delivery it receives itself (DeliveryKind, MetaWebhookFixtureTest).
func TestKindIsWhatLaravelSays(t *testing.T) {
	raw, err := os.ReadFile("../../../packages/contracts/fixtures/meta-webhook.json")
	if err != nil {
		t.Fatal(err)
	}
	var f struct {
		Kinds []struct {
			Name, Body   string
			OnlyStatuses bool `json:"only_statuses"`
		}
	}
	if err := json.Unmarshal(raw, &f); err != nil || len(f.Kinds) == 0 {
		t.Fatal("no kinds in the fixture", err)
	}
	for _, k := range f.Kinds {
		parts, err := Split([]byte(k.Body), 1<<20)
		if err != nil || len(parts) != 1 || parts[0].Statuses != k.OnlyStatuses {
			t.Errorf("%s: %+v, %v", k.Name, parts, err)
		}
	}
}

func TestPartsCannotGrowWithoutEnd(t *testing.T) {
	change := `{"field":"messages","value":{"metadata":{"phone_number_id":"1"}}}`
	body := `{"entry":[{"id":"` + strings.Repeat("9", 100_000) + `","changes":[` + strings.Repeat(change+",", 999) + change + `]}]}`
	if _, err := Split([]byte(body), 1<<20); err != ErrTooLarge {
		t.Fatalf("a %d-byte body gave %v", len(body), err)
	}
}

func TestStatusesTravelApartOnlyWhenTheyAreAlone(t *testing.T) {
	change := func(field, value string) string {
		return `{` + field + `"value":{"metadata":{"phone_number_id":"1"}` + value + `}}`
	}
	status, message := `,"statuses":[{"id":"wamid.1"}]`, `,"messages":[{"id":"wamid.2"}]`
	for name, c := range map[string]struct {
		changes string
		want    bool
	}{
		"a status":                    {change(`"field":"messages",`, status), true},
		"two":                         {change(`"field":"messages",`, status) + "," + change(``, status), true},
		"with an empty messages list": {change(``, status+`,"messages":[]`), true},
		"a message":                   {change(`"field":"messages",`, message), false},
		"both in one change":          {change(`"field":"messages",`, status+message), false},
		"both in one delivery":        {change(`"field":"messages",`, status) + "," + change(`"field":"messages",`, message), false},
		"another field":               {change(`"field":"smb_message_echoes",`, status), false},
		"neither":                     {change(`"field":"messages",`, `,"errors":[{"code":1}]`), false},
	} {
		parts, err := Split([]byte(`{"entry":[{"id":"9","changes":[`+c.changes+`]}]}`), 1<<20)
		if err != nil || len(parts) != 1 || parts[0].Statuses != c.want {
			t.Errorf("%s: %+v %v", name, parts, err)
		}
	}
}

func FuzzSplitNeverPanicsAndWritesJSON(f *testing.F) {
	f.Add([]byte(`{"object":"x","entry":[{"id":1.50,"changes":[{"field":"a","value":{"metadata":{"phone_number_id":"é"}}}]}]}`))
	f.Add([]byte(`{"entry":{"0":{"id":"12\n","changes":{"a":{"field":7,"0":{},"field":8}}}}}`))
	f.Fuzz(func(t *testing.T, body []byte) {
		out, ok := normalize(body)
		if ok != (ok && json.Valid(body)) || ok && !json.Valid(out) {
			t.Fatalf("%q gave %q", body, out)
		}
		if ok {
			if again, _ := normalize(out); string(again) != string(out) && !strings.Contains(string(body), "-0") {
				t.Fatalf("%q then %q", out, again)
			}
		}
		parts, _ := Split(body, 1<<20)
		for _, p := range parts {
			if p.Key == "" || !json.Valid(p.Value) {
				t.Fatalf("%q gave %q: %q", body, p.Key, p.Value)
			}
		}
	})
}

func TestTimesAndIdsOnlyGoUp(t *testing.T) {
	c := &Clock{last: time.Now().Add(time.Hour).UnixMicro()} // the clock was just set back an hour
	id, at := c.Next()
	for range 5000 {
		nextID, next := c.Next()
		if !next.After(at) || nextID.String() <= id.String() {
			t.Fatalf("%s %s, then %s %s", at, id, next, nextID)
		}
		id, at = nextID, next
	}
	if v := id.String(); v[14] != '7' || !strings.ContainsRune("89ab", rune(v[19])) {
		t.Fatalf("%s isn't a UUIDv7", v)
	}
}

func TestARecordReadsBackAsItWas(t *testing.T) {
	c := &Clock{}
	id, at := c.Next()
	d, err := Read(Record(Part{Key: "PNID", Value: []byte("{}")}, id, at))
	if err != nil || d.ID != id || !d.At.Equal(at) || d.Key != "PNID" {
		t.Fatalf("%+v %v", d, err)
	}
	r := Record(Part{Key: "PNID", Value: []byte("{}")}, id, at)
	r.Headers[2].Value = []byte("2")
	if _, err := Read(r); err == nil || err.Error() != "version" {
		t.Fatalf("a newer record was read: %v", err)
	}
}

func TestEachWorkspaceOfAnAccountGetsARowOfItsOwn(t *testing.T) {
	id, a, b := uuid.NewV7(), uuid.New(), uuid.New()
	if ForWorkspace(id, a) != ForWorkspace(id, a) || ForWorkspace(id, a) == ForWorkspace(id, b) {
		t.Fatal("not one id per workspace")
	}
	if ForWorkspace(id, a).String()[:18] != id.String()[:18] {
		t.Fatal("the time is lost")
	}
}

var status = []byte(`{"object":"whatsapp_business_account","entry":[{"id":"106540000001","changes":[{"value":{"messaging_product":"whatsapp","metadata":{"display_phone_number":"15550000001","phone_number_id":"106540000002"},"statuses":[{"id":"wamid.HBgMMjAxMDAwMDAwMDAxFQIAERgSQTAwMDAwMDAwMDAwMDAwMDAwAA==","status":"delivered","timestamp":"1766600000","recipient_id":"201000000001","conversation":{"id":"abcdef0123456789abcdef0123456789","origin":{"type":"marketing"}},"pricing":{"billable":true,"pricing_model":"PMP","category":"marketing","type":"regular"}}]},"field":"messages"}]}]}`)

func BenchmarkSplitAStatus(b *testing.B) {
	b.SetBytes(int64(len(status)))
	b.ReportAllocs()
	for b.Loop() {
		if parts, _ := Split(status, MaxRecord); len(parts) != 1 || !parts[0].Statuses {
			b.Fatal("not one part")
		}
	}
}
