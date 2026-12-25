package platform

import (
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"io"
	"log/slog"
	"os"
	"regexp"
	"strings"
)

// Logger writes one JSON object per line. A WhatsApp message id holds the customer's phone number in base64, so none
// gets into a line as it is, wherever it stands: in a value, an error or a payload.
func Logger(service string) *slog.Logger {
	return slog.New(slog.NewJSONHandler(messageIDs{os.Stdout, logKey()}, nil)).With("service", service)
}

// logKey is APP_KEY where the service has it (the dispatcher): its lines and Laravel's then name a message the same way.
// The others make a key of their own, good for the lines of one process.
func logKey() []byte {
	if key := (&Env{}).Str("APP_KEY", ""); key != "" {
		return []byte(key)
	}
	key := make([]byte, 32)
	_, _ = rand.Read(key)
	return key
}

// messageIDs replaces message ids in what is written through it, as Laravel does (App\Support\Observability\Redactor::messageIds,
// which says why it is keyed; packages/contracts/fixtures/log-message-ids.json holds both to it). slog writes a line in one piece.
type messageIDs struct {
	to  io.Writer
	key []byte
}

var (
	messageID = regexp.MustCompile(`(?i)wamid(?:\.(?:[A-Za-z0-9+/_-]|\\+/|%2[BF])+)+(?:=|%3D){0,2}`)
	encoded   = regexp.MustCompile(`(?:[MNO][DTjz][AEIMQUYcgk][w-z0-5]){3,}`) // the number of an id that lost its beginning
	plain     = strings.NewReplacer(`\`, "", "%2F", "/", "%2f", "/", "%2B", "+", "%2b", "+", "%3D", "=", "%3d", "=")
	letters   = strings.NewReplacer("0", "g", "1", "h", "2", "i", "3", "j", "4", "k", "5", "l", "6", "m", "7", "n", "8", "o", "9", "p")
)

func (m messageIDs) Write(line []byte) (int, error) {
	if _, err := m.to.Write(encoded.ReplaceAllLiteral(messageID.ReplaceAllFunc(line, m.short), []byte("***"))); err != nil {
		return 0, err
	}
	return len(line), nil
}

func (m messageIDs) short(id []byte) []byte {
	mac := hmac.New(sha256.New, m.key)
	mac.Write([]byte("message id in a log|" + strings.TrimRight(plain.Replace(string(id)), "=")))
	return []byte("wamid_" + letters.Replace(hex.EncodeToString(mac.Sum(nil))[:12]))
}
