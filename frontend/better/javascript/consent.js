/* exported LibreSpeedConsent */
/**
 * The settings of the better pages, read from settings.json before a test starts.
 *
 * LibreSpeedConsent.ready                   a promise that resolves once settings were read
 * LibreSpeedConsent.telemetryEnabled()      whether the server has telemetry
 * LibreSpeedConsent.settings()              the content of settings.json
 */
var LibreSpeedConsent = (function () {
  "use strict";

  var enabled = false;
  var loaded = {};

  var ready = window
    .fetch("settings.json")
    .then(function (response) {
      return response.json();
    })
    .then(function (settings) {
      if (settings && typeof settings === "object") loaded = settings;
      var level = loaded.telemetry_level;
      // Match the levels the worker sends a result with.
      enabled = ["basic", "full", "debug"].indexOf(level) >= 0;
    })
    .catch(function () {
      // Without settings from the server, no telemetry settings are applied.
    });

  return {
    ready: ready,
    telemetryEnabled: function () {
      return enabled;
    },
    settings: function () {
      return loaded;
    }
  };
})();
