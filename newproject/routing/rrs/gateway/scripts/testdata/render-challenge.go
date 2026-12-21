// Render the actual embedded templates for browser regression tests.
package main

import (
	"encoding/json"
	"os"
	"rrs/web/pages"
)

func main() {
	template := pages.MustRead("challenge.html")
	if err := json.NewEncoder(os.Stdout).Encode(map[string]string{
		"en":    pages.LocalizeChallenge(template, "en"),
		"zh-CN": pages.LocalizeChallenge(template, "zh-CN"),
	}); err != nil {
		panic(err)
	}
}
