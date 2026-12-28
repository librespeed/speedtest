/* global s, SPEEDTEST_SERVERS:writable, LibreSpeedI18n, LibreSpeedMeter, LibreSpeedHistory */
/* exported initServers, startStop, setConnMode */
/**
 * Speed test of the better page (index-better.html)
 *
 * The page sets SPEEDTEST_SERVERS and creates the Speedtest object s before loading this file. The markup calls
 * initServers (body onload), startStop and setConnMode.
 */
function I(id) {
  return document.getElementById(id);
}

function t(key, fallback, parameters) {
  return LibreSpeedI18n.t(key, fallback, parameters);
}

function format(value) {
  value = Number(value);
  // A measurement that failed comes as "Fail"
  if (isNaN(value)) return "--";
  if (value < 10) return value.toFixed(2);
  if (value < 100) return value.toFixed(1);
  return value.toFixed(0);
}

function selectServer(index) {
  s.setSelectedServer(SPEEDTEST_SERVERS[index]);
  showSponsor(SPEEDTEST_SERVERS[index]);
}

// Whether settings.json turns the telemetry on: it decides the privacy consent, the sending of the result and the sharing
var telemetryEnabled = false;

// The link of the result and its picture come from the server, which only gives a test an id with telemetry. The picture is
// drawn in the modern style, which is the one that reads best (results/index.php also draws a classic one)
function resultUrl(entry) {
  // Relative to the page, so a slash in its query does not count
  return new URL("results/?id=" + encodeURIComponent(entry.testId) + "&style=modern", window.location.href).href;
}

// The icon of a button of the pill. Without icons the button shows its text.
function copyIcon(name, text) {
  return (window.LibreSpeedIcons && window.LibreSpeedIcons.html(name)) || text;
}

// A button of the pill of the share dialog: an icon with its name for the screen readers and the tip. After the copy it
// shows a check mark (or a cross when it failed) for a moment, and the result is told to the screen readers.
// action() returns a promise of the copy.
function setCopyButton(id, key, fallback, action) {
  var button = I(id);
  var timer = null;
  var label = t(key, fallback);
  var idle = function () {
    button.title = label;
    button.setAttribute("aria-label", label);
    button.innerHTML = copyIcon(button.getAttribute("data-icon"), label);
    I("shareStatus").textContent = "";
  };
  var show = function (icon, message) {
    button.title = message;
    button.setAttribute("aria-label", message);
    button.innerHTML = copyIcon(icon, message);
    I("shareStatus").textContent = message;
    window.clearTimeout(timer);
    timer = window.setTimeout(idle, 3000);
  };
  idle();
  button.onclick = function () {
    action().then(
      function () {
        show("check", t("share.copied", "Copied!"));
      },
      function () {
        show("close", t("share.failed", "Failed"));
      }
    );
  };
}

// The picture of the result is a PNG. The promise goes to the clipboard item, so Safari still sees the click.
function copyPicture(url) {
  var blob = window.fetch(url).then(function (response) {
    if (!response.ok) throw new Error("The picture was not loaded");
    return response.blob();
  });
  return navigator.clipboard.write([new window.ClipboardItem({ "image/png": blob })]);
}

function openShare(entry) {
  var url = resultUrl(entry);
  I("shareImage").src = url;
  // The pill has what the browser can copy: a link needs the clipboard, a picture needs it to take images
  var canCopyLink = !!navigator.clipboard;
  var canCopyPicture = canCopyLink && !!window.ClipboardItem;
  I("shareCopy").style.display = canCopyLink ? "" : "none";
  I("shareCopyImage").style.display = canCopyPicture ? "" : "none";
  I("sharePill").style.display = canCopyLink ? "" : "none";
  setCopyButton("shareCopy", "share.copy", "Copy link", function () {
    return navigator.clipboard.writeText(url);
  });
  setCopyButton("shareCopyImage", "share.copy-image", "Copy image", function () {
    return copyPicture(url);
  });
  I("shareDialog").showModal();
}

LibreSpeedConsent.ready.then(function () {
  telemetryEnabled = LibreSpeedConsent.telemetryEnabled();
  // The privacy policy tells what this server really does
  I("privacyServer").hidden = !telemetryEnabled;
  I("privacyLocal").hidden = telemetryEnabled;
  // The share icons of the history depend on it
  testHistory.render();
});

I("shareDialog").addEventListener("click", function (event) {
  // A click on the dark area around the picture closes it
  if (event.target === this) this.close();
});

// SERVER AUTO SELECTION
function initServers() {
  if (SPEEDTEST_SERVERS.length == 0) {
    // standalone installation: just make the UI visible
    I("loading").className = "hidden";
    I("serverArea").style.display = "none";
    I("testWrapper").className = "visible";
    initUI();
    return;
  }
  var noServersAvailable = function () {
    I("message").textContent = t("classic.no-servers", "No servers available");
  };
  var runServerSelect = function () {
    s.selectServer(function (server) {
      if (server == null) {
        noServersAvailable();
        return;
      }
      I("loading").className = "hidden";
      // Sort the servers by country, then by city. Names look like "City, Country", "City, Country (qualifier)",
      // "City, Country, Provider" or "Country"
      var parseServerName = function (name) {
        var parts = (name || "").split(",");
        for (var p = 0; p < parts.length; p++) parts[p] = parts[p].trim();
        var country = parts.length >= 2 ? parts[1] : parts[0];
        var city = parts.length >= 2 ? parts[0] : "";
        return { country: country.replace(/\s*\([^)]*\)\s*/g, "").trim(), city: city };
      };
      var indexed = [];
      for (var j = 0; j < SPEEDTEST_SERVERS.length; j++) indexed.push({ idx: j, server: SPEEDTEST_SERVERS[j] });
      indexed.sort(function (a, b) {
        var pa = parseServerName(a.server.name);
        var pb = parseServerName(b.server.name);
        return pa.country.localeCompare(pb.country) || pa.city.localeCompare(pb.city);
      });
      for (var i = 0; i < indexed.length; i++) {
        if (indexed[i].server.pingT == -1) continue;
        var option = document.createElement("option");
        option.value = indexed[i].idx;
        option.textContent = LibreSpeedI18n.serverName(indexed[i].server);
        if (indexed[i].server === server) option.selected = true;
        I("server").appendChild(option);
      }
      // With a single server there is nothing to choose
      if (I("server").options.length < 2) I("serverArea").style.display = "none";
      showSponsor(server);
      I("testWrapper").className = "visible";
      initUI();
    });
  };
  if (typeof SPEEDTEST_SERVERS === "string") {
    // The list of servers is fetched from the given URL
    s.loadServerList(SPEEDTEST_SERVERS, function (servers) {
      if (servers == null) {
        noServersAvailable();
      } else {
        SPEEDTEST_SERVERS = servers;
        runServerSelect();
      }
    });
  } else {
    s.addTestPoints(SPEEDTEST_SERVERS);
    runServerSelect();
  }
}

// UI CODE
var uiData = null;
var aborting = false; // from the abort to the end of the test

// Connections of the test: single is one in each direction, multiple is the default of LibreSpeed (6 for the download,
// 3 for the upload). The choice is kept in the browser
var CONN_KEY = "librespeed-better-connections";
var CONN_SETTINGS = { single: { dl: 1, ul: 1 }, multi: { dl: 6, ul: 3 } };
var connMode = "multi";
try {
  if (window.localStorage.getItem(CONN_KEY) === "single") connMode = "single";
} catch (error) {
  // Without storage the default is used
}

function applyConnMode() {
  // The engine does not take new parameters during a test (for example right after an abort)
  if (s.getState() == 3) return;
  s.setParameter("xhr_dlMultistream", CONN_SETTINGS[connMode].dl);
  s.setParameter("xhr_ulMultistream", CONN_SETTINGS[connMode].ul);
}

function renderConn(running) {
  var buttons = document.querySelectorAll("#connArea button[data-conn]");
  for (var i = 0; i < buttons.length; i++) {
    buttons[i].setAttribute("aria-checked", String(buttons[i].getAttribute("data-conn") === connMode));
    buttons[i].disabled = !!running;
  }
}

function setConnMode(mode) {
  if (s.getState() == 3) return;
  connMode = mode === "single" ? "single" : "multi";
  try {
    window.localStorage.setItem(CONN_KEY, connMode);
  } catch (error) {
    // The choice then only lasts until the page is closed
  }
  applyConnMode();
  renderConn(false);
}

// The start/abort button, the server list and the connections follow the state of the test
function setRunningUI(running) {
  var button = I("startStopBtn");
  var abortable = running && !aborting;
  button.className = abortable ? "running" : "";
  button.textContent = abortable ? t("classic.abort", "Abort") : t("classic.start", "Start");
  // While an abort ends the engine is still busy: nothing can be started or changed
  button.disabled = aborting;
  I("server").disabled = running;
  renderConn(running);
}

// The name of the server of the test, "" for a standalone installation (getSelectedServer throws without a server)
function selectedServerName() {
  try {
    return s.getSelectedServer().name || "";
  } catch (error) {
    return "";
  }
}

function recordSpeedtest() {
  try {
    testHistory.add({
      date: Date.now(),
      dl: uiData.dlStatus,
      ul: uiData.ulStatus,
      ping: uiData.pingStatus,
      jitter: uiData.jitterStatus,
      ip: uiData.clientIp,
      testId: uiData.testId,
      conn: connMode,
      server: selectedServerName()
    });
  } catch (error) {
    // The history is a convenience, it must not break the page
  }
}

function startStop() {
  if (s.getState() == 3) {
    // the test is running: abort. The controls come back in onend, as the abort is not immediate
    if (aborting) return;
    aborting = true;
    s.abort();
    initUI();
  } else {
    // Avoid a modal prompt, but retain the settings-readiness gate before configuring the test.
    LibreSpeedConsent.ready.then(startTest);
  }
}

function startTest() {
  if (s.getState() == 3) return;
  // The settings of the server (settings.json), as the modern design applies them. The connection mode comes after, so
  // the choice of the person wins
  var settings = LibreSpeedConsent.settings();
  Object.keys(settings).forEach(function (key) {
    s.setParameter(key, settings[key]);
  });
  applyConnMode();
  // The result goes to the server (results/telemetry.php) only when settings.json turns the telemetry on, which is also
  // when the privacy policy is asked first (consent.js). Without it the test has no id and nothing to share.
  if (!LibreSpeedConsent.telemetryEnabled()) s.setParameter("telemetry_level", "off");
  uiData = null;
  setRunningUI(true);
  s.onupdate = function (data) {
    uiData = data;
  };
  s.onend = function (aborted) {
    // The engine can report a normal end after an abort (a telemetry answer that was already on its way)
    var cancelled = aborted || aborting;
    aborting = false;
    setRunningUI(false);
    if (cancelled) {
      // Nothing of an aborted test stays on the page
      uiData = null;
      applyConnMode();
      return;
    }
    updateUI(true);
    recordSpeedtest();
  };
  s.start();
}

function oscillate() {
  return 1 + 0.02 * Math.sin(Date.now() / 100);
}

function drawMeters(download, upload, downloadProgress, uploadProgress) {
  LibreSpeedMeter.draw(I("dlMeter"), download, { token: "--primary", progress: downloadProgress });
  LibreSpeedMeter.draw(I("ulMeter"), upload, { token: "--secondary", progress: uploadProgress });
}

// The IP card: LibreSpeed sends "IP - ISP, Country", split at the first " - " (without it everything is the IP)
function renderIp(text) {
  var card = I("ipCard");
  text = (text || "").trim();
  if (!text) {
    card.style.display = "none";
    return;
  }
  var separator = text.indexOf(" - ");
  I("ipAddr").textContent = separator > -1 ? text.slice(0, separator) : text;
  I("ipIsp").textContent = separator > -1 ? text.slice(separator + 3) : "";
  I("ipIsp").style.display = separator > -1 ? "" : "none";
  card.style.display = "";
}

function renderSubs(ping, jitter) {
  I("pingText").textContent = ping;
  I("jitText").textContent = jitter;
}

// Reads the data sent back by the test and updates the UI
function updateUI(forced) {
  if (!forced && s.getState() != 3) return;
  if (uiData == null || aborting) return;
  var status = uiData.testState;
  renderIp(uiData.clientIp);
  I("dlText").textContent = status == 1 && uiData.dlStatus == 0 ? "..." : format(uiData.dlStatus);
  I("ulText").textContent = status == 3 && uiData.ulStatus == 0 ? "..." : format(uiData.ulStatus);
  drawMeters(
    LibreSpeedMeter.amount(Number(uiData.dlStatus * (status == 1 ? oscillate() : 1))),
    LibreSpeedMeter.amount(Number(uiData.ulStatus * (status == 3 ? oscillate() : 1))),
    Number(uiData.dlProgress),
    Number(uiData.ulProgress)
  );
  renderSubs(format(uiData.pingStatus), format(uiData.jitterStatus));
}

// Update the UI every frame
function frame() {
  window.requestAnimationFrame(frame);
  updateUI();
}

// (Re)initialize the UI
function initUI() {
  drawMeters(0, 0, 0, 0);
  I("dlText").textContent = "";
  I("ulText").textContent = "";
  renderSubs("--", "--");
  renderIp("");
  setRunningUI(s.getState() == 3);
  applyConnMode();
  testHistory.render();
}

// The meters of a page with no test running: the finished result stays, else they are empty
function repaintIdleMeters() {
  if (s.getState() == 3) return;
  if (uiData) updateUI(true);
  else drawMeters(0, 0, 0, 0);
}

// The canvas text and the colors follow the font, the text size and the theme
window.addEventListener("fontchange", repaintIdleMeters);
window.addEventListener("accessibilitychange", repaintIdleMeters);
window.addEventListener("themechange", repaintIdleMeters);
window.addEventListener("i18nchange", function () {
  if (I("testWrapper").className === "visible") setRunningUI(s.getState() == 3);
  // The server names that have a text in the language of the page
  if (typeof SPEEDTEST_SERVERS === "string") return;
  Array.prototype.forEach.call(I("server").options, function (option) {
    if (SPEEDTEST_SERVERS[option.value])
      option.textContent = LibreSpeedI18n.serverName(SPEEDTEST_SERVERS[option.value]);
  });
});
frame();

// TEST HISTORY (see test-history.js)
// The median of a field of the rows of a period, "--" when none has it
function medianText(rows, field) {
  var value = LibreSpeedPeriods.median(LibreSpeedPeriods.values(rows, field));
  return value === null ? "--" : format(value);
}

var testHistory = LibreSpeedHistory.create({
  key: "librespeed-better-history",
  // What the person should know about this history, as toasts, once in each session. With telemetry the server also
  // keeps its own copy of each test
  notices: function () {
    var list = [{ key: "history-local", text: t("history.local-note", "Saved only in this browser, on this device.") }];
    if (telemetryEnabled) {
      list.push({
        key: "history-server",
        text: t(
          "history.server-note",
          "This server also keeps every speed test it receives (see the privacy policy). Clearing this history does not delete them."
        )
      });
    }
    return list;
  },
  // With telemetry the server keeps its own copy of each test, which this button does not delete
  confirmText: function () {
    return telemetryEnabled
      ? t(
          "history.confirm-server",
          "Delete all the test history saved in this browser? The results kept by the server are not deleted."
        )
      : t("history.confirm", "Delete all the test history saved in this browser?");
  },
  // One small row per result, for the history by period: no IP, numbers or null
  summary: {
    key: "librespeed-better-history-summary",
    // The single and the multiple connections are not the same measure, so they are shown apart
    group: function (row) {
      return row.conn;
    },
    groupLabel: function (value) {
      return value === "single" ? t("history.single", "Single (1↓ / 1↑)") : t("history.multi", "Multiple (6↓ / 3↑)");
    },
    // The tests to one server are not the tests to another: a list of the servers, when the history has more than one. A
    // server is written as in the list of the page, in the language of the page, and the ones saved without it are
    // unknown
    filter: {
      value: function (row) {
        return row.server;
      },
      label: function (value) {
        if (!value) return t("history.unknown", "Unknown");
        var servers = typeof SPEEDTEST_SERVERS === "object" ? SPEEDTEST_SERVERS : [];
        for (var i = 0; i < servers.length; i++)
          if (servers[i].name === value) return LibreSpeedI18n.serverName(servers[i]);
        return value;
      }
    },
    // The download is what is followed from a period to the next
    trend: function (rows) {
      return LibreSpeedPeriods.median(LibreSpeedPeriods.values(rows, "dl"));
    },
    // The columns of the file of the latest results: fixed names, for a spreadsheet or a script
    csvColumns: [
      {
        label: "date",
        value: function (row) {
          return LibreSpeedHistory.formatDateTime(row.t);
        }
      },
      {
        label: "download_mbps",
        value: function (row) {
          return row.dl;
        }
      },
      {
        label: "upload_mbps",
        value: function (row) {
          return row.ul;
        }
      },
      {
        label: "ping_ms",
        value: function (row) {
          return row.ping;
        }
      },
      {
        label: "jitter_ms",
        value: function (row) {
          return row.jitter;
        }
      },
      {
        label: "connection",
        value: function (row) {
          return row.conn;
        }
      },
      {
        label: "server",
        value: function (row) {
          return row.server;
        }
      },
      {
        label: "id",
        value: function (row) {
          return row.id;
        }
      }
    ],
    columns: [
      {
        label: function () {
          return t("history.col-tests", "Tests");
        },
        value: function (rows) {
          return String(rows.length);
        }
      },
      {
        label: function () {
          return t("history.col-download", "Download (Mbit/s)");
        },
        value: function (rows) {
          return medianText(rows, "dl");
        }
      },
      {
        label: function () {
          return t("history.col-upload", "Upload (Mbit/s)");
        },
        value: function (rows) {
          return medianText(rows, "ul");
        }
      },
      {
        label: function () {
          return t("history.col-ping", "Ping (ms)");
        },
        value: function (rows) {
          return medianText(rows, "ping");
        }
      }
    ],
    fromEntry: function (entry) {
      var number = LibreSpeedHistory.number;
      return {
        t: entry.date,
        dl: number(entry.dl, true),
        ul: number(entry.ul, true),
        ping: number(entry.ping),
        jitter: number(entry.jitter),
        conn: entry.conn === "single" ? "single" : "multi",
        server: entry.server || "",
        // The id the server gave the test (telemetry), kept as it came: the privacy policy asks for it to delete a result
        id: entry.testId ? String(entry.testId) : null
      };
    }
  },
  header: function (entry) {
    return {
      date: LibreSpeedHistory.formatDate(entry.date),
      metrics: [format(entry.dl) + " Mbit/s ↓︎", format(entry.ping) + " ms"]
    };
  },
  rows: function (entry) {
    var rows = [[t("history.upload", "Upload"), format(entry.ul) + " Mbit/s"]];
    if (entry.conn) {
      rows.push([
        t("history.mode", "Mode"),
        entry.conn === "single" ? t("history.single", "Single (1↓ / 1↑)") : t("history.multi", "Multiple (6↓ / 3↑)")
      ]);
    }
    rows.push([t("metric.jitter", "Jitter"), format(entry.jitter) + " ms"], ["IP", entry.ip || "--"]);
    if (entry.testId) rows.push([t("classic.test-id", "Test ID:").replace(/:$/, ""), entry.testId]);
    return rows;
  },
  canShare: function (entry) {
    return telemetryEnabled && !!entry.testId;
  },
  onShare: openShare
});
