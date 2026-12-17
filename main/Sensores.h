#pragma once
#include <Arduino.h>
#include <Preferences.h>
#include <algorithm>

constexpr int FOOD = 25, WATER = 26, PUMP = 13, LEVEL = 18;
// XKC-Y25-V measured on this installation: HIGH with water, LOW without water.
constexpr int LEVEL_WET = HIGH, LEVEL_DRY = LOW;
struct ServoConfig {
  int closed, opened, fine;
  uint32_t travel, limit, noFlow;
  float maximum, tolerance, fineAt;
};
struct Settings {
  uint32_t version = 3;
  int32_t tare = 0;
  uint32_t stableCounts = 0;
  bool tared = false, levelVerified = false, pumpEnabled = false;
  float scale = 0, zero = 0, empty = 0, full = 0, low = 0;
  float tdsScale = 0, tdsLow = 0, tdsHigh = 0, mlPerSecond = 0;
  uint32_t pumpOn = 0, pumpWait = 0, pumpMax = 0;
  ServoConfig food = {}, water = {};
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
bool validPump(const Settings &s) {
  return s.pumpOn > 0 && s.pumpOn <= s.pumpMax && s.pumpMax <= 60000 && s.pumpWait >= 1000 &&
         s.pumpWait <= 86400000;
}
bool validSettings(const Settings &s) {
  return s.version == 3 && s.stableCounts <= 100000 && between(s.tare, -8388608, 8388607) &&
         between(abs(s.scale), 0, 1e7) && between(s.zero, 0, 100) && between(s.full, 0, 4000) &&
         between(s.empty, 0, 4000) && (s.full == 0 || s.full < s.empty) && between(s.low, 0, 100) &&
         between(s.tdsScale, 0, 10000) && between(s.tdsLow, 0, s.tdsHigh) &&
         between(s.tdsHigh, 0, 1000) && between(s.mlPerSecond, 0, 10000) &&
         (!s.food.limit || validFood(s.food)) && (!s.water.limit || validServo(s.water, 5000)) &&
         (!s.pumpOn || validPump(s));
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
Window weight, distance, tds;
byte wetSamples = 0, drySamples = 0;
uint32_t lastWetSample = 0;
bool highLevelVerified = false;
bool waterKnown() {
  return highLevelVerified && cfg.levelVerified && millis() - lastWetSample <= 150 &&
         (wetSamples >= 5 || drySamples >= 5);
}
bool wet() { return waterKnown() && wetSamples >= 5 && digitalRead(LEVEL) == LEVEL_WET; }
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
float ppmBase(float mv) {
  float v = mv / 1000;
  return 0.5f * ((133.42f * v - 255.86f) * v + 857.39f) * v;
}
