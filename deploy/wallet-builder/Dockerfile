# Reproducible Android build environment for Inji Wallet v0.22.1 (per its README):
# JDK 17, Node 18.17.1, Android SDK platform/build-tools 35. Gradle fetches the NDK/CMake
# it needs (licences accepted below).
FROM eclipse-temurin:17-jdk-jammy

ARG NODE_VERSION=18.17.1
ARG CMDLINE_TOOLS=11076708
ENV ANDROID_HOME=/opt/android-sdk \
    ANDROID_SDK_ROOT=/opt/android-sdk \
    GRADLE_USER_HOME=/cache/gradle \
    npm_config_cache=/cache/npm \
    NODE_OPTIONS=--max-old-space-size=8192
ENV PATH=/opt/node/bin:$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$PATH

RUN apt-get update && apt-get install -y --no-install-recommends \
      curl unzip git python3 make g++ xz-utils ca-certificates \
    && rm -rf /var/lib/apt/lists/*

RUN curl -fsSL https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-x64.tar.xz -o /tmp/node.tar.xz \
    && mkdir -p /opt/node && tar -xJf /tmp/node.tar.xz -C /opt/node --strip-components=1 && rm /tmp/node.tar.xz \
    && npm install -g npm@8.19.3

RUN mkdir -p $ANDROID_HOME/cmdline-tools \
    && curl -fsSL https://dl.google.com/android/repository/commandlinetools-linux-${CMDLINE_TOOLS}_latest.zip -o /tmp/tools.zip \
    && unzip -q /tmp/tools.zip -d $ANDROID_HOME/cmdline-tools && mv $ANDROID_HOME/cmdline-tools/cmdline-tools $ANDROID_HOME/cmdline-tools/latest \
    && rm /tmp/tools.zip \
    && yes | sdkmanager --licenses >/dev/null \
    && sdkmanager "platform-tools" "platforms;android-35" "build-tools;35.0.0" "ndk;21.4.7075529" "cmake;3.22.1" >/dev/null

WORKDIR /build

# react-native-mmkv-storage (and RN 0.74 libraries) also require NDK 26.1; keep the SDK
# writable so Gradle can add any other component it needs as the non-root build user.
RUN sdkmanager "ndk;26.1.10909125" >/dev/null && chmod -R a+rwX $ANDROID_HOME
# build-tools 34 is requested by react-native-vector-icons; preinstalled so a build does not
# depend on downloading it (a dropped connection failed a build).
RUN sdkmanager "build-tools;34.0.0" && chmod -R a+rwX $ANDROID_HOME/build-tools
