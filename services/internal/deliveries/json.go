package deliveries

import (
	"bytes"
	"math"
	"strconv"
	"unicode/utf16"
	"unicode/utf8"
)

// Meta's body is stored as Laravel stores it: read with PHP's json_decode($body, true), written with json_encode. That
// changes some values (an empty object becomes [], a whole number past 64 bits becomes a float, the last of two equal
// keys wins, an object with the keys "0", "1", … becomes a list) and refuses some bodies Go's own decoder takes (broken
// UTF-8, half a surrogate pair). The drain reads what PHP would have written, so this does the same, in one pass and
// without building a tree. packages/contracts/fixtures/meta-webhook.json holds both sides to it.

// PHP's default depth of 512 counts the value itself.
const maxDepth = 511

type member struct{ start, colon, end int } // in out: "key" is [start:colon], its value [colon+1:end]

type normalizer struct {
	in      []byte
	pos     int
	out     []byte
	depth   int
	members []member // of every object still open
}

// normalize gives body as PHP would write it back, and false where json_decode gives null for an error.
func normalize(body []byte) ([]byte, bool) {
	if !utf8.Valid(body) {
		return nil, false
	}
	n := &normalizer{in: body, out: make([]byte, 0, len(body)+len(body)/8+16)}
	if !n.value() {
		return nil, false
	}
	n.space()
	return n.out, n.pos == len(n.in)
}

func (n *normalizer) space() {
	for n.pos < len(n.in) {
		switch n.in[n.pos] {
		case ' ', '\t', '\r', '\n':
			n.pos++
		default:
			return
		}
	}
}

// next skips white space and takes c if it is there.
func (n *normalizer) next(c byte) bool {
	n.space()
	if n.pos < len(n.in) && n.in[n.pos] == c {
		n.pos++
		return true
	}
	return false
}

func (n *normalizer) value() bool {
	n.space()
	if n.pos >= len(n.in) {
		return false
	}
	switch c := n.in[n.pos]; c {
	case '{', '[':
		if n.depth++; n.depth > maxDepth {
			return false
		}
		n.pos++
		read := n.array
		if c == '{' {
			read = n.object
		}
		ok := read()
		n.depth--
		return ok
	case '"':
		return n.str()
	case 't':
		return n.word("true")
	case 'f':
		return n.word("false")
	case 'n':
		return n.word("null")
	default:
		return n.number()
	}
}

func (n *normalizer) word(w string) bool {
	if !bytes.HasPrefix(n.in[n.pos:], []byte(w)) {
		return false
	}
	n.pos += len(w)
	n.out = append(n.out, w...)
	return true
}

func (n *normalizer) array() bool {
	n.out = append(n.out, '[')
	if n.next(']') {
		n.out = append(n.out, ']')
		return true
	}
	for {
		if !n.value() {
			return false
		}
		if n.next(']') {
			n.out = append(n.out, ']')
			return true
		}
		if !n.next(',') {
			return false
		}
		n.out = append(n.out, ',')
	}
}

func (n *normalizer) object() bool {
	open, first := len(n.out), len(n.members)
	defer func() { n.members = n.members[:first] }()
	n.out = append(n.out, '{')
	if n.next('}') {
		n.out = append(n.out[:open], '[', ']')
		return true
	}
	for {
		n.space()
		m := member{start: len(n.out)}
		if n.pos >= len(n.in) || n.in[n.pos] != '"' || !n.str() || !n.next(':') {
			return false
		}
		m.colon = len(n.out)
		n.out = append(n.out, ':')
		if !n.value() {
			return false
		}
		m.end = len(n.out)
		n.members = append(n.members, m)
		if n.next('}') {
			n.out = append(n.out, '}')
			n.close(open, n.members[first:])
			return true
		}
		if !n.next(',') {
			return false
		}
		n.out = append(n.out, ',')
	}
}

// close writes the object again where PHP's array isn't the object that was read: equal keys, or a list's keys.
func (n *normalizer) close(open int, members []member) {
	kept, repeated := n.unique(members)
	list := true
	for i, m := range kept {
		if key := n.out[m.start+1 : m.colon-1]; string(key) != strconv.Itoa(i) {
			list = false
			break
		}
	}
	if !repeated && !list {
		return
	}
	again := make([]byte, 0, len(n.out)-open)
	for i, m := range kept {
		if i > 0 {
			again = append(again, ',')
		}
		if !list {
			again = append(again, n.out[m.start:m.colon+1]...)
		}
		again = append(again, n.out[m.colon+1:m.end]...)
	}
	ends := "{}"
	if list {
		ends = "[]"
	}
	n.out = append(append(append(n.out[:open], ends[0]), again...), ends[1])
}

// unique keeps one member per key: the last value, in the first one's place.
func (n *normalizer) unique(members []member) (kept []member, repeated bool) {
	key := func(m member) []byte { return n.out[m.start:m.colon] }
	if len(members) <= 16 {
		for i := 1; i < len(members) && !repeated; i++ {
			for j := range i {
				if bytes.Equal(key(members[i]), key(members[j])) {
					repeated = true
					break
				}
			}
		}
		if !repeated {
			return members, false
		}
	}
	at := make(map[string]int, len(members))
	kept = make([]member, 0, len(members))
	for _, m := range members {
		if i, found := at[string(key(m))]; found {
			kept[i], repeated = m, true
			continue
		}
		at[string(key(m))] = len(kept)
		kept = append(kept, m)
	}
	return kept, repeated
}

func (n *normalizer) number() bool {
	start, whole := n.pos, true
	if n.pos < len(n.in) && n.in[n.pos] == '-' {
		n.pos++
	}
	if n.pos < len(n.in) && n.in[n.pos] == '0' {
		n.pos++
	} else if !n.digits() {
		return false
	}
	if n.pos < len(n.in) && n.in[n.pos] == '.' {
		n.pos++
		whole = false
		if !n.digits() {
			return false
		}
	}
	if n.pos < len(n.in) && (n.in[n.pos] == 'e' || n.in[n.pos] == 'E') {
		n.pos++
		whole = false
		if n.pos < len(n.in) && (n.in[n.pos] == '+' || n.in[n.pos] == '-') {
			n.pos++
		}
		if !n.digits() {
			return false
		}
	}
	text := string(n.in[start:n.pos])
	if whole {
		if i, err := strconv.ParseInt(text, 10, 64); err == nil {
			n.out = strconv.AppendInt(n.out, i, 10)
			return true
		}
	}
	f, _ := strconv.ParseFloat(text, 64)
	if math.IsInf(f, 0) {
		// PHP can't write it and answers 500 for as long as Meta repeats it. Kept as it came: PostgreSQL decides.
		n.out = append(n.out, text...)
		return true
	}
	n.out = appendFloat(n.out, f)
	return true
}

func (n *normalizer) digits() bool {
	start := n.pos
	for n.pos < len(n.in) && n.in[n.pos] >= '0' && n.in[n.pos] <= '9' {
		n.pos++
	}
	return n.pos > start
}

// appendFloat writes the shortest digits that read back as f, the way PHP does (serialize_precision = -1).
func appendFloat(dst []byte, f float64) []byte {
	if f == 0 {
		if math.Signbit(f) {
			return append(dst, "-0"...)
		}
		return append(dst, '0')
	}
	var buf [32]byte
	e := strconv.AppendFloat(buf[:0], f, 'e', -1, 64)
	mark := bytes.IndexByte(e, 'e')
	exp, _ := strconv.Atoi(string(e[mark+1:]))
	if exp >= -4 && exp < 17 {
		return strconv.AppendFloat(dst, f, 'f', -1, 64)
	}
	dst = append(dst, e[:mark]...)
	if bytes.IndexByte(e[:mark], '.') < 0 {
		dst = append(dst, ".0"...)
	}
	dst = append(dst, 'e')
	if exp > 0 {
		dst = append(dst, '+')
	}
	return strconv.AppendInt(dst, int64(exp), 10)
}

func (n *normalizer) str() bool {
	n.pos++
	n.out = append(n.out, '"')
	for n.pos < len(n.in) {
		c := n.in[n.pos]
		switch {
		case c == '"':
			n.pos++
			n.out = append(n.out, '"')
			return true
		case c < 0x20:
			return false
		case c == '\\':
			r, ok := n.escaped()
			if !ok {
				return false
			}
			n.out = appendRune(n.out, r)
		case c == 0xE2: // U+2028 and U+2029 are escaped
			r, size := utf8.DecodeRune(n.in[n.pos:])
			n.pos += size
			n.out = appendRune(n.out, r)
		default:
			n.pos++
			n.out = append(n.out, c)
		}
	}
	return false
}

func (n *normalizer) escaped() (rune, bool) {
	if n.pos+1 >= len(n.in) {
		return 0, false
	}
	c := n.in[n.pos+1]
	n.pos += 2
	switch c {
	case '"', '\\', '/':
		return rune(c), true
	case 'b':
		return '\b', true
	case 'f':
		return '\f', true
	case 'n':
		return '\n', true
	case 'r':
		return '\r', true
	case 't':
		return '\t', true
	case 'u':
		r, ok := n.hex4()
		if !ok || !utf16.IsSurrogate(r) {
			return r, ok
		}
		if n.pos+1 >= len(n.in) || n.in[n.pos] != '\\' || n.in[n.pos+1] != 'u' {
			return 0, false
		}
		n.pos += 2
		low, ok := n.hex4()
		pair := utf16.DecodeRune(r, low)
		return pair, ok && pair != utf8.RuneError
	}
	return 0, false
}

func (n *normalizer) hex4() (rune, bool) {
	if n.pos+4 > len(n.in) {
		return 0, false
	}
	r := rune(0)
	for _, c := range n.in[n.pos : n.pos+4] {
		switch {
		case c >= '0' && c <= '9':
			r = r<<4 | rune(c-'0')
		case c >= 'a' && c <= 'f':
			r = r<<4 | rune(c-'a'+10)
		case c >= 'A' && c <= 'F':
			r = r<<4 | rune(c-'A'+10)
		default:
			return 0, false
		}
	}
	n.pos += 4
	return r, true
}

func appendRune(dst []byte, r rune) []byte {
	const hex = "0123456789abcdef"
	switch r {
	case '"', '\\':
		return append(dst, '\\', byte(r))
	case '\b':
		return append(dst, `\b`...)
	case '\f':
		return append(dst, `\f`...)
	case '\n':
		return append(dst, `\n`...)
	case '\r':
		return append(dst, `\r`...)
	case '\t':
		return append(dst, `\t`...)
	case 0x2028:
		return append(dst, `\u2028`...)
	case 0x2029:
		return append(dst, `\u2029`...)
	}
	if r < 0x20 {
		return append(dst, '\\', 'u', '0', '0', hex[r>>4], hex[r&15])
	}
	return utf8.AppendRune(dst, r)
}
