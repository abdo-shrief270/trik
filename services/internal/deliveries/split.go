// Package deliveries is what the intake and the writer agree on: how Meta's body is cut into parts, and the record that
// carries each part through Redpanda (ADR 0017).
package deliveries

import (
	"bytes"
	"errors"
	"strings"
)

// Part is what one number, or one business account ("waba:<id>"), gets of a delivery.
type Part struct {
	Key   string
	Value []byte
	// Statuses: nothing but "sent", "delivered", "read" and "failed". They travel apart from what customers write.
	Statuses bool
}

// ErrTooLarge: the parts repeat the ids around each change, so a small body made for it could grow without end.
var ErrTooLarge = errors.New("the parts are larger than allowed")

// Split cuts a delivery into one part per number, as WebhookController::splitByNumber() does. A body that isn't JSON, or
// names no number, has no parts. The parts together stay under limit bytes.
//
// One difference: a business account id sent as a float of 15 digits or more keeps its digits here, PHP drops it.
func Split(body []byte, limit int) ([]Part, error) {
	doc, ok := normalize(body)
	if !ok {
		return nil, nil
	}
	object := get(doc, "object")
	if null(object) {
		object = []byte(`"whatsapp_business_account"`)
	}
	var parts []Part
	at, size := map[string]int{}, 0
	each(get(doc, "entry"), func(entry []byte) bool {
		id := get(entry, "id")
		if id == nil {
			id = []byte("null")
		}
		each(get(entry, "changes"), func(change []byte) bool {
			key := partKey(change, id)
			if key == "" {
				return true
			}
			i, found := at[key]
			if !found {
				i = len(parts)
				at[key] = i
				v := append(append([]byte(`{"object":`), object...), `,"entry":[`...)
				parts = append(parts, Part{Key: key, Value: v, Statuses: true})
				size += len(v) + len("]}") + len(key)
			}
			size += len(id) + len(change) + len(`,{"id":,"changes":[]}`)
			if size > limit {
				return false
			}
			parts[i].Statuses = parts[i].Statuses && onlyStatuses(change)
			v := parts[i].Value
			if found {
				v = append(v, ',')
			}
			v = append(append(v, `{"id":`...), id...)
			v = append(append(v, `,"changes":[`...), change...)
			parts[i].Value = append(v, "]}"...)
			return true
		})
		return size <= limit
	})
	if size > limit {
		return nil, ErrTooLarge
	}
	for i := range parts {
		parts[i].Value = append(parts[i].Value, "]}"...)
	}
	return parts, nil
}

// partKey says who a change is for: the number it names, or the account when it is news about the account itself.
func partKey(change, entryID []byte) string {
	if number := get(get(get(change, "value"), "metadata"), "phone_number_id"); len(number) > 2 && number[0] == '"' {
		return text(number)
	}
	field := get(change, "field")
	if len(change) == 0 || change[0] != '{' || null(field) || string(field) == `"messages"` {
		return ""
	}
	id := string(entryID)
	switch {
	case id == "true":
		id = "1" // PHP's (string) true
	case strings.HasPrefix(id, `"`):
		id = text(entryID)
	}
	digits := strings.TrimSuffix(id, "\n") // PHP's $ also matches before a last new line
	if len(digits) < 1 || len(digits) > 25 || strings.Trim(digits, "0123456789") != "" {
		return ""
	}
	return "waba:" + id
}

func onlyStatuses(change []byte) bool {
	field, value := get(change, "field"), get(change, "value")
	has := func(name string) bool { v := get(value, name); return !null(v) && string(v) != "[]" }
	return (null(field) || string(field) == `"messages"`) && has("statuses") && !has("messages")
}

func null(v []byte) bool { return v == nil || string(v) == "null" }

// text reads a string that normalize wrote.
func text(quoted []byte) string {
	inner := quoted[1 : len(quoted)-1]
	if bytes.IndexByte(inner, '\\') < 0 {
		return string(inner)
	}
	n := &normalizer{in: inner}
	var b strings.Builder
	for n.pos < len(n.in) {
		if n.in[n.pos] == '\\' {
			r, _ := n.escaped()
			b.WriteRune(r)
			continue
		}
		b.WriteByte(n.in[n.pos])
		n.pos++
	}
	return b.String()
}

// get and each walk what normalize wrote: valid, without white space, every key once.

func get(v []byte, name string) (found []byte) {
	if len(v) == 0 || v[0] != '{' {
		return nil
	}
	walk(v, func(key, value []byte) bool {
		if string(key[1:len(key)-1]) == name {
			found = value
		}
		return found == nil
	})
	return found
}

// each visits a list's or an object's values, as PHP's foreach does. Anything else has none.
func each(v []byte, visit func([]byte) bool) {
	if len(v) == 0 || (v[0] != '[' && v[0] != '{') {
		return
	}
	walk(v, func(_, value []byte) bool { return visit(value) })
}

func walk(v []byte, visit func(key, value []byte) bool) {
	object := v[0] == '{'
	for i := 1; i < len(v)-1; {
		var key []byte
		if object {
			end := skip(v, i)
			key = v[i:end]
			i = end + 1
		}
		end := skip(v, i)
		if !visit(key, v[i:end]) {
			return
		}
		i = end + 1
	}
}

// skip gives where the value that starts at i ends.
func skip(v []byte, i int) int {
	depth := 0
	for ; i < len(v); i++ {
		switch v[i] {
		case '"':
			for i++; v[i] != '"'; i++ {
				if v[i] == '\\' {
					i++
				}
			}
		case '[', '{':
			depth++
		case ']', '}':
			if depth == 0 {
				return i
			}
			depth--
		case ',', ':':
			if depth == 0 {
				return i
			}
			continue
		default:
			continue
		}
		if depth == 0 {
			return i + 1
		}
	}
	return i
}
