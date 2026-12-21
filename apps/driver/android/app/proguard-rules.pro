# Navigation SDK for Android (through google_navigation_flutter).
#
# With code shrinking (R8) on and none of this, the map view comes up blank in the release build: found on a
# phone with 2.0.0 (100), fixed in 2.0.0 (101) by turning shrinking off. Google lists an R8 fault for the SDK
# version this plugin brings (7.9.0), issue 586824094, and gives keep rules for two internal classes
# (…internal.alt.ax and subclasses of …internal.alt.bc):
# https://developers.google.com/maps/documentation/navigation/android-sdk/release-notes
#
# Those two names change with every SDK version, and a rule for the wrong version does nothing and says
# nothing. So the whole SDK is kept instead: it covers those classes in any version, and anything else R8 would
# rename inside the SDK. The rest of the app is still shrunk. The Play build checks that the SDK's classes are
# in the bundle under their own names.
-keep class com.google.android.libraries.navigation.** { *; }
-keep interface com.google.android.libraries.navigation.** { *; }

# The plugin's own Android side (platform views, message channels).
-keep class com.google.maps.flutter.navigation.** { *; }
