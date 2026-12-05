#!/usr/bin/env bash
# Builds tests/Fixtures/music: tiny tagged audio files, one per case sync must handle.
# Usage: tests/Fixtures/make-music.sh tests/Fixtures/music   (needs ffmpeg)
set -euo pipefail
R="$1"; T="$(mktemp -d)"
rm -rf "$R"; mkdir -p "$R/Artist One/Album A" "$R/Comp" "$R/Untagged"
ff() { ffmpeg -hide_banner -loglevel error -y "$@"; }
sil=(-f lavfi -t 0.3 -i anullsrc=r=22050:cl=mono)
ff -f lavfi -i color=c=0xc03020:s=16x16 -frames:v 1 "$T/red.png"
ff -f lavfi -i color=c=0x2050c0:s=16x16 -frames:v 1 "$R/Comp/cover.jpg"
ff "${sil[@]}" -i "$T/red.png" -map 0:a -map 1:v -c:a libmp3lame -b:a 32k -c:v png -disposition:v attached_pic -id3v2_version 3 \
  -metadata title="First" -metadata artist="Artist One" -metadata album_artist="Artist One" -metadata album="Album A" \
  -metadata track="1/2" -metadata disc="1/1" -metadata date="2001" -metadata genre="Rock" \
  -metadata REPLAYGAIN_TRACK_GAIN="-6.25 dB" -metadata REPLAYGAIN_TRACK_PEAK="0.950000" "$R/Artist One/Album A/01 First.mp3"
ff "${sil[@]}" -c:a libmp3lame -b:a 32k -id3v2_version 3 \
  -metadata title="Second" -metadata artist="Artist One" -metadata album_artist="Artist One" -metadata album="Album A" \
  -metadata track="2/2" -metadata date="2001" -metadata genre="Rock" "$R/Artist One/Album A/02 Second.mp3"
cp "$R/Artist One/Album A/02 Second.mp3" "$R/Artist One/Album A/02 Second_639164743125524231.mp3"
ff "${sil[@]}" -c:a flac -metadata TITLE="Song X" -metadata ARTIST="Band X" -metadata ALBUM="Hits Comp" -metadata COMPILATION=1 \
  -metadata TRACKNUMBER=1 -metadata DATE="1997-05-12" "$R/Comp/01 Song X.flac"
ff "${sil[@]}" -c:a flac -metadata TITLE="Song Y" -metadata ARTIST="Band Y" -metadata ALBUMARTIST="VA" -metadata ALBUM="Hits Comp" \
  -metadata TRACKNUMBER=2 -metadata DATE="1997-05-12" "$R/Comp/02 Song Y.flac"
ff "${sil[@]}" -c:a libmp3lame -b:a 32k -map_metadata -1 -write_id3v1 0 -id3v2_version 0 "$R/Untagged/mystery.mp3"
echo "not audio" > "$R/Comp/notes.txt"
rm -rf "$T"
