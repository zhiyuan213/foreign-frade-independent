package guard

import (
	"encoding/json"
	"log"
	"net/http"
)

const tlsObservationHeader = "X-Rrs-Tls-Observation"

type tlsObservation struct {
	Ciphers     string `json:"tlsClientCiphersSha1,omitempty"`
	Extensions  string `json:"tlsClientExtensionsSha1,omitempty"`
	HelloLength string `json:"tlsClientHelloLength,omitempty"`
	TLSVersion  string `json:"tlsVersion,omitempty"`
	Protocol    string `json:"httpProtocol,omitempty"`
}

// Consume before collection and proxying. An empty object counts toward
// coverage when a trusted Worker saw a request with no populated fields.
func consumeTLSObservation(h http.Header, trusted bool) {
	values := h.Values(tlsObservationHeader)
	h.Del(tlsObservationHeader)
	if !trusted || len(values) != 1 || len(values[0]) > 512 {
		return
	}
	var observation *tlsObservation
	if json.Unmarshal([]byte(values[0]), &observation) != nil || observation == nil {
		return
	}
	// Re-encode only the allowlisted fields, never raw request headers.
	record, err := json.Marshal(observation)
	if err == nil {
		log.Printf("[tls-observation] %s", record)
	}
}
