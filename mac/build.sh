#!/bin/zsh
# Builds Musca.app into mac/build. Usage: ./build.sh [debug|release]
set -e
cd "${0:A:h}"
CONFIG=${1:-release}
# Releases run on both Apple Silicon and Intel Macs.
ARCHS=(); [ $CONFIG = release ] && ARCHS=(--arch arm64 --arch x86_64)
swift build -c $CONFIG $ARCHS
APP=build/Musca.app
rm -rf $APP && mkdir -p $APP/Contents/{MacOS,Resources}
cp "$(swift build -c $CONFIG $ARCHS --show-bin-path)/Musca" $APP/Contents/MacOS/
cp Resources/Info.plist $APP/Contents/
cp Resources/*.js $APP/Contents/Resources/
[ -f Resources/AppIcon.icns ] && cp Resources/AppIcon.icns $APP/Contents/Resources/
codesign --force --options runtime -s "${SIGN_ID:--}" $APP
echo "Built $PWD/$APP"
