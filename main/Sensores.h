#pragma once
#include <Arduino.h>
#include <Preferences.h>
#include <algorithm>

constexpr int FOOD = 25, RFID_SS = 26, RFID_RST = 27;
constexpr int RFID_SCK = 18, RFID_MISO = 34, RFID_MOSI = 13;

struct ServoConfig {
  int closed, opened, fine;
  uint32_t travel, limit, noFlow;
  float maximum, tolerance, fineAt;
};
// Matches the v3 layout exactly. Only the weight and hopper references are migrated.
struct LegacySettings {
  uint32_t version;
  int32_t tare;
  uint32_t stableCounts;
  bool tared, levelVerified, pumpEnabled;
  float scale, zero, empty, full, low;
  float tdsScale, tdsLow, tdsHigh, mlPerSecond;
  uint32_t pumpOn, pumpWait, pumpMax;
  ServoConfig food, water;
};
struct Settings {
  uint32_t version = 4;
  int32_t tare = 0;
  uint32_t stableCounts = 0;
  bool tared = false;
  float scale = 0, zero = 0, empty = 0, full = 0, low = 0;
  ServoConfig food = {};
};
Settings cfg;
Preferences nvs;

bool between(float x, float lo, float hi) { return isfinite(x) && x >= lo && x <= hi; }
bool validServo(const ServoConfig &s, float maxAmount) {
  return s.closed >= 0 && s.closed <= 180 && s.opened >= 0 && s.opened <= 180 &&
         s.closed != s.opened && between(s.travel, 100, 3000) && s.limit > s.travel &&
         s.limit <= 30000 && between(s.maximum, 1, maxAmount);
}
bool validFood(const ServoConfig &s) {
  return validServo(s, 5000) && between(s.noFlow, 500, s.limit) &&
         between(s.tolerance, 0, s.maximum) && between(s.fineAt, 0, s.maximum) &&
         (s.fineAt == 0 || (s.fine > min(s.closed, s.opened) && s.fine < max(s.closed, s.opened)));
}
bool validSettings(const Settings &s) {
  return s.version == 4 && s.stableCounts <= 100000 && between(s.tare, -8388608, 8388607) &&
         between(abs(s.scale), 0, 1e7) && between(s.zero, 0, 100) && between(s.full, 0, 4000) &&
         between(s.empty, 0, 4000) && (s.full == 0 || s.full < s.empty) && between(s.low, 0, 100) &&
         (!s.food.limit || validFood(s.food));
}
bool save(const Settings &next) {
  if (!validSettings(next) || nvs.putBytes("settings", &next, sizeof next) != sizeof next)
    return false;
  cfg = next;
  return true;
}
struct Window {
  float samples[5] = {};
  uint32_t last = 0;
  byte count = 0, index = 0;
  void clear() { count = index = 0; }
  void add(float x) {
    if (millis() - last > 600)
      clear();
    samples[index] = x;
    index = (index + 1) % 5;
    if (count < 5)
      count++;
    last = millis();
  }
  bool fresh() const { return count == 5 && millis() - last <= 600; }
  float value() const {
    if (!fresh())
      return NAN;
    float copy[5];
    std::copy(samples, samples + 5, copy);
    std::sort(copy, copy + 5);
    return copy[2];
  }
  float spread() const {
    if (!fresh())
      return NAN;
    auto limits = std::minmax_element(samples, samples + 5);
    return *limits.second - *limits.first;
  }
  bool stable(float span) const { return spread() <= span; }
};
Window weight, distance;
float grams() {
  if (!cfg.tared || cfg.scale == 0)
    return NAN;
  float g = (weight.value() - cfg.tare) / cfg.scale;
  if (!between(g, -cfg.zero, 5000))
    return NAN;
  return g <= cfg.zero ? 0 : g;
}
bool stableWeight() {
  return weight.stable(cfg.stableCounts ? cfg.stableCounts : max(8.0f, abs(cfg.scale) * cfg.zero));
}
