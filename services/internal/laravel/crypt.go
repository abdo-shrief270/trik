// Package laravel reads what Laravel wrote.
package laravel

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"strings"
)

// ErrUnreadable means that no key decrypts the value. It never says more: neither the value nor a key.
var ErrUnreadable = errors.New("no key reads this value")

// Encrypter opens Laravel's encrypted columns (AES-256-CBC with an HMAC): with APP_KEY, else with APP_PREVIOUS_KEYS.
type Encrypter struct{ keys [][]byte }

func NewEncrypter(key, previous string) (*Encrypter, error) {
	e := &Encrypter{}
	for i, k := range append([]string{key}, strings.Split(previous, ",")...) {
		if k = strings.TrimSpace(k); k == "" && i > 0 {
			continue
		}
		raw := []byte(k)
		if encoded, ok := strings.CutPrefix(k, "base64:"); ok {
			var err error
			if raw, err = base64.StdEncoding.DecodeString(encoded); err != nil {
				return nil, errors.New("an application key is not base64")
			}
		}
		if len(raw) != 32 {
			return nil, errors.New("an application key must have 32 bytes")
		}
		e.keys = append(e.keys, raw)
	}
	return e, nil
}

type payload struct {
	IV    string `json:"iv"`
	Value string `json:"value"`
	MAC   string `json:"mac"`
}

// Decrypt opens a value Laravel wrote with encrypt($value, serialize: false), as every encrypted cast does.
func (e *Encrypter) Decrypt(sealed string) ([]byte, error) {
	raw, err := base64.StdEncoding.DecodeString(sealed)
	if err != nil {
		return nil, ErrUnreadable
	}
	var p payload
	if json.Unmarshal(raw, &p) != nil {
		return nil, ErrUnreadable
	}
	iv, errIV := base64.StdEncoding.DecodeString(p.IV)
	value, errValue := base64.StdEncoding.DecodeString(p.Value)
	mac, errMAC := hex.DecodeString(p.MAC)
	if errIV != nil || errValue != nil || errMAC != nil || len(iv) != aes.BlockSize || len(value) == 0 || len(value)%aes.BlockSize != 0 {
		return nil, ErrUnreadable
	}
	for _, key := range e.keys {
		h := hmac.New(sha256.New, key)
		h.Write([]byte(p.IV + p.Value))
		if !hmac.Equal(h.Sum(nil), mac) {
			continue
		}
		block, err := aes.NewCipher(key)
		if err != nil {
			return nil, ErrUnreadable
		}
		plain := make([]byte, len(value))
		cipher.NewCBCDecrypter(block, iv).CryptBlocks(plain, value)
		pad := int(plain[len(plain)-1])
		if pad < 1 || pad > aes.BlockSize {
			return nil, ErrUnreadable
		}
		return plain[:len(plain)-pad], nil
	}
	return nil, ErrUnreadable
}
