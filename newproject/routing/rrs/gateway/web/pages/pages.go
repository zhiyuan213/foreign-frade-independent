// Package pages 用 embed.FS 嵌入三个 HTML 页面。
package pages

import "embed"

//go:embed cloak.html ad.html challenge.html
var FS embed.FS

func MustRead(name string) string {
	b, err := FS.ReadFile(name)
	if err != nil {
		panic(err)
	}
	return string(b)
}
