package dispatch

import (
	"encoding/json"
	"os"
	"reflect"
	"strings"
	"testing"
)

type fixture struct {
	Record   json.RawMessage `json:"record"`
	Requests []struct {
		ID    string          `json:"id"`
		Phone string          `json:"phone"`
		Body  json.RawMessage `json:"body"`
	} `json:"requests"`
	CallbackData string `json:"callback_data"`
}

func readFixture(t testing.TB) fixture {
	raw, err := os.ReadFile("../../../packages/contracts/fixtures/whatsapp.send_batch.v1.json")
	if err != nil {
		t.Fatal(err)
	}
	var f fixture
	if err := json.Unmarshal(raw, &f); err != nil {
		t.Fatal(err)
	}
	return f
}

func TestTheRequestIsTheOnePHPSends(t *testing.T) {
	f := readFixture(t)
	b, err := ParseBatch(f.Record)
	if err != nil {
		t.Fatal(err)
	}
	if b.Lease != "2026-12-25T10:05:00.123456+00:00" || len(b.Sends) != 3 || b.Shard != 1 {
		t.Fatalf("%+v", b)
	}
	for i, r := range f.Requests {
		body, err := b.Body(r.Phone, b.Sends[i].components, "")
		if err != nil {
			t.Fatal(err)
		}
		var got, want any
		if json.Unmarshal(body, &got) != nil || json.Unmarshal(r.Body, &want) != nil || !reflect.DeepEqual(got, want) {
			t.Errorf("send %d:\n%s\nwant\n%s", i, body, r.Body)
		}
	}
}

func TestMetaGetsTheSendsIDAndNobodyElse(t *testing.T) {
	f := readFixture(t)
	b, err := ParseBatch(f.Record)
	if err != nil {
		t.Fatal(err)
	}
	for provider, want := range map[string]any{"meta_cloud": f.CallbackData, "360dialog": nil} {
		body, err := b.Body("201000000001", nil, Number{Provider: provider}.tag(b.Sends[0].ID))
		var got map[string]any
		if err != nil || json.Unmarshal(body, &got) != nil || got["biz_opaque_callback_data"] != want {
			t.Errorf("%s: %s", provider, body)
		}
	}
}

func TestABadRecordIsNamedWithoutItsContent(t *testing.T) {
	good := string(readFixture(t).Record)
	for name, change := range map[string][2]string{
		"schema": {"send_batch.v1", "send_batch.v2"}, "workspace": {"00aa", "00a?"}, "lease": {"T10:05:00.123456+00:00", " tomorrow"},
		"no template": {`"summer_sale"`, `""`}, "a send's id": {`-000000000002`, `-00000000000'`}, "created": {`T09:59:58+00:00`, ""},
	} {
		if !strings.Contains(good, change[0]) {
			t.Fatal(name)
		}
		_, err := ParseBatch([]byte(strings.Replace(good, change[0], change[1], 1)))
		if err == nil || strings.Contains(err.Error(), "summer") || strings.Contains(err.Error(), "0199") {
			t.Errorf("%s: %v", name, err)
		}
	}
	for _, raw := range []string{"", "null", "[]", "{}", good[:200], `{"schema":"whatsapp.send_batch.v1"}`} {
		if _, err := ParseBatch([]byte(raw)); err == nil {
			t.Errorf("%.20q was taken", raw)
		}
	}
}

func BenchmarkParseBatch200(b *testing.B) {
	var r map[string]any
	_ = json.Unmarshal(readFixture(b).Record, &r)
	sends := make([]map[string]any, 200)
	for i := range sends {
		sends[i] = map[string]any{"id": "0199f1a0-0000-7000-8000-000000000001"}
	}
	r["data"].(map[string]any)["sends"] = sends
	raw, _ := json.Marshal(r)
	for b.Loop() {
		if _, err := ParseBatch(raw); err != nil {
			b.Fatal(err)
		}
	}
	b.ReportMetric(float64(b.Elapsed().Nanoseconds())/float64(b.N*200), "ns/send")
}

func BenchmarkBody(b *testing.B) {
	batch, _ := ParseBatch(readFixture(b).Record)
	for b.Loop() {
		if _, err := batch.Body("201000000001", nil, ""); err != nil {
			b.Fatal(err)
		}
	}
}
