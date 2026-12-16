#pragma once
#include <stdint.h>

enum class OrderStatus { accept, ignore, expired };

class Orders {
  uint32_t session = 0;
  uint64_t last = 0;

public:
  constexpr OrderStatus check(uint32_t active, uint32_t token, uint64_t id, int64_t now, int64_t expiry) {
    if (session != active) {
      session = active;
      last = 0;
    }
    if (!active || token != active || id == 0 || id <= last)
      return OrderStatus::ignore;
    if (now < 1700000000 || expiry <= now || expiry > now + 30)
      return OrderStatus::expired;
    last = id;
    return OrderStatus::accept;
  }
};
