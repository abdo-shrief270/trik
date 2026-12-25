package laravel

import (
	"encoding/base64"
	"strings"
	"testing"
)

// Written by Illuminate\Encryption\Encrypter with a key of 32 times the letter k: encrypt($json, false).
const (
	sealed      = "eyJpdiI6ImxlaDQ0RVNGbzlUWU83ZmUyemdocWc9PSIsInZhbHVlIjoidWZGYjVJME5ndThUOWF2THpEMGRDOW5GWDBCLzZleFN1Wmllak1ibGNKaVBNSlhRclBCWVdnN0ZBVDFieVJQTiIsIm1hYyI6IjNkNDFjOTgyYzVhMTVjYTkxZDdjMjVhNzM2ZjZiZTA4NGY1Yzg1Yjk4NjU4ODU2ZWU0Y2IzODJmZDQ5MTVkODUiLCJ0YWciOiIifQ=="
	sealedEmpty = "eyJpdiI6InI3MEE0QWhiVDV6b0ZtdGdMVFA2OVE9PSIsInZhbHVlIjoiVDZYc1lxVVB3VUg3cXZTbVJjSnhLUT09IiwibWFjIjoiZjMzNmJlNjIzZjg0MTNjNTViNmUyMmYxNmUzOTM3YTUxZTViODg2NzI2NGJkNWFjYzI5NjNkNGM0MTAzMGY3NCIsInRhZyI6IiJ9"
)

func key(letter string) string {
	return "base64:" + base64.StdEncoding.EncodeToString([]byte(strings.Repeat(letter, 32)))
}

func TestReadsWhatLaravelWrote(t *testing.T) {
	for name, keys := range map[string][2]string{
		"the current key":          {key("k"), ""},
		"a previous key":           {key("n"), key("o") + ", " + key("k")},
		"a key that is not base64": {strings.Repeat("k", 32), ""},
	} {
		e, err := NewEncrypter(keys[0], keys[1])
		if err != nil {
			t.Fatal(name, err)
		}
		if got, err := e.Decrypt(sealed); err != nil || string(got) != `{"access_token":"tok\/\u00e9","n":null}` {
			t.Errorf("%s: %q %v", name, got, err)
		}
		if got, err := e.Decrypt(sealedEmpty); err != nil || string(got) != "[]" {
			t.Errorf("%s: %q %v", name, got, err)
		}
	}
}

func TestRefusesAnythingElse(t *testing.T) {
	e, _ := NewEncrypter(key("x"), "")
	good, _ := NewEncrypter(key("k"), "")
	raw, _ := base64.StdEncoding.DecodeString(sealed)
	changed := base64.StdEncoding.EncodeToString([]byte(strings.Replace(string(raw), `"value":"u`, `"value":"v`, 1)))
	for _, try := range []struct {
		e     *Encrypter
		value string
	}{{e, sealed}, {good, changed}, {good, ""}, {good, "e30="}, {good, "not base64"}} {
		if got, err := try.e.Decrypt(try.value); err != ErrUnreadable || got != nil {
			t.Errorf("%q %v", got, err)
		}
	}
	for _, bad := range []string{"", "short", "base64:!!", "base64:" + base64.StdEncoding.EncodeToString([]byte("short"))} {
		if _, err := NewEncrypter(bad, ""); err == nil || (bad != "" && strings.Contains(err.Error(), bad)) {
			t.Errorf("key %q: %v", bad, err)
		}
	}
}
