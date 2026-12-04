(() => {
  // Works both when hosted at /tourcompanion/ and via relative api/
  const API_BASE = "api/";

  let currentLang = "en";
  let voiceEnabled = true;
  let userCoords = null;
  let allDestinations = [];
  let allAliases = [];
  let allPhrases = [];
  let selectedModalDest = null;

  // ------------------------------------------------------------------
  // Navigation Tabs
  // ------------------------------------------------------------------
  function switchTab(tabName) {
    document.querySelectorAll(".tab-panel").forEach((el) => el.classList.remove("active"));
    document.querySelectorAll(".nav-btn").forEach((btn) => {
      btn.classList.toggle("active", btn.dataset.tab === tabName);
    });
    const target = document.getElementById(`tab-${tabName}`);
    if (target) target.classList.add("active");
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  document.querySelectorAll("[data-tab]").forEach((el) => {
    el.addEventListener("click", () => switchTab(el.dataset.tab));
  });

  // ------------------------------------------------------------------
  // Voice & GPS Controls
  // ------------------------------------------------------------------
  const btnVoiceToggle = document.getElementById("btnVoiceToggle");
  btnVoiceToggle.addEventListener("click", () => {
    voiceEnabled = !voiceEnabled;
    btnVoiceToggle.textContent = voiceEnabled ? "🔊 Voice ON" : "🔇 Voice OFF";
    if (!voiceEnabled && "speechSynthesis" in window) {
      window.speechSynthesis.cancel();
    }
  });

  function speakText(text, langHint) {
    if (!voiceEnabled || !("speechSynthesis" in window)) return;
    window.speechSynthesis.cancel();
    const utter = new SpeechSynthesisUtterance(text);
    const hint = (langHint || currentLang).toLowerCase();
    utter.lang = hint.startsWith("ta") ? "ta-IN" : hint.startsWith("hi") ? "hi-IN" : "en-IN";
    utter.rate = 0.95;
    window.speechSynthesis.speak(utter);
  }

  const btnUseGps = document.getElementById("btnUseGps");
  btnUseGps.addEventListener("click", () => {
    if (!("geolocation" in navigator)) {
      appendBotMessage("Browser geolocation is not supported on this device.");
      return;
    }
    setStatus("Getting location...");
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        userCoords = { lat: pos.coords.latitude, lon: pos.coords.longitude };
        btnUseGps.textContent = "📍 GPS Ready";
        setStatus("Online • GPS ready");
      },
      () => {
        setStatus("Online • ready to help");
        appendBotMessage("Unable to access browser GPS. You can still ask about any Chennai destination or say 'From <origin> to <destination>'.");
      },
      { timeout: 8000 }
    );
  });

  // ------------------------------------------------------------------
  // Language Switch
  // ------------------------------------------------------------------
  document.querySelectorAll(".chat-controls .lang-btn").forEach((btn) => {
    btn.addEventListener("click", () => {
      document.querySelectorAll(".chat-controls .lang-btn").forEach((b) => b.classList.remove("active"));
      btn.classList.add("active");
      currentLang = btn.dataset.lang;
    });
  });

  // ------------------------------------------------------------------
  // Chat Helpers & Transport / REMEMBER Card Pipeline
  // ------------------------------------------------------------------
  const chatMessages = document.getElementById("chatMessages");
  const chatInput = document.getElementById("chatInput");
  const chatStatus = document.getElementById("chatStatus");

  function setStatus(text) {
    chatStatus.textContent = text;
  }

  function appendUserMessage(text) {
    const row = document.createElement("div");
    row.className = "msg-row msg-user";
    const bubble = document.createElement("div");
    bubble.className = "msg-bubble user-bubble";
    bubble.textContent = text;
    row.appendChild(bubble);
    chatMessages.appendChild(row);
    chatMessages.scrollTop = chatMessages.scrollHeight;
  }

  function appendBotMessage(text, rememberLines = []) {
    const row = document.createElement("div");
    row.className = "msg-row msg-bot";

    const img = document.createElement("img");
    img.src = "assets/semmozhi.png";
    img.alt = "Semmozhi";
    img.className = "msg-mini-avatar";

    const bubble = document.createElement("div");
    bubble.className = "msg-bubble bot-bubble";
    bubble.textContent = text;

    row.appendChild(img);
    row.appendChild(bubble);
    chatMessages.appendChild(row);

    if (rememberLines.length > 0) {
      const card = document.createElement("div");
      card.className = "remember-card";
      const title = document.createElement("div");
      title.className = "remember-title";
      title.textContent = "REMEMBER";
      card.appendChild(title);
      rememberLines.forEach((line) => {
        const div = document.createElement("div");
        div.className = "remember-line";
        div.textContent = line;
        card.appendChild(div);
      });
      chatMessages.appendChild(card);
    }

    chatMessages.scrollTop = chatMessages.scrollHeight;
    speakText(text, currentLang);
  }

  function resolveDestinationFromQuery(query) {
    const lower = query.toLowerCase();
    // Longest alias match first (mirrors DestinationAliasMatcher)
    const sorted = [...allAliases].sort((a, b) => b.alias.length - a.alias.length);
    for (const a of sorted) {
      if (a.alias && lower.includes(a.alias.toLowerCase())) {
        return a.canonical_name || a.destination_name;
      }
    }
    for (const d of allDestinations) {
      if (lower.includes(d.name.toLowerCase())) return d.name;
    }
    return null;
  }

  function isTransportQuery(query) {
    return /\b(bus|metro|subway|train|transport|transit|travel\s+to|want\s+to\s+go|need\s+to\s+go|going\s+to|how\s+(?:can|do|to)\s+(?:i\s+)?(?:go|get|reach)|government\s+transport|from\s+.+\s+to)\b/i.test(
      query
    );
  }

  async function handleTransportQuery(query) {
    const destName = resolveDestinationFromQuery(query);
    if (!destName) {
      return null; // Fall back to query.php
    }

    const modePref = /\b(metro|subway)\b/i.test(query)
      ? "subway"
      : /\b(bus)\b/i.test(query)
      ? "bus"
      : "both";

    const destRes = await fetch(
      `${API_BASE}destination-transport.php?destination=${encodeURIComponent(destName)}`
    ).then((r) => r.json());

    if (!destRes || destRes.status !== "success") {
      return null;
    }

    const lines = [];
    const remember = [];
    const nearestBus = destRes.summary?.nearest_bus_stop;
    const nearestMetro = destRes.summary?.nearest_metro_station;

    // If user granted GPS, try live origin routing
    if (userCoords) {
      try {
        if (modePref !== "subway" && nearestBus) {
          const nearby = await fetch(
            `${API_BASE}transport-nearby.php?lat=${userCoords.lat}&lon=${userCoords.lon}&radius_km=2.5`
          ).then((r) => r.json());
          const originBus = nearby?.stops?.[0];
          if (originBus) {
            const routeRes = await fetch(
              `${API_BASE}transport-routes.php?origin=${encodeURIComponent(originBus.stop_name)}&destination=${encodeURIComponent(nearestBus.stop_name)}`
            ).then((r) => r.json());
            const direct = routeRes?.direct_routes?.[0];
            const transfer = routeRes?.transfer_routes?.[0];
            if (direct) {
              lines.push(
                `Your nearest verified bus stop is ${originBus.stop_name} (~${Math.round(originBus.distance_m || 0)} m).\nTake Bus ${direct.route_short_name || direct.route_name} directly to ${nearestBus.stop_name} (~${nearestBus.distance_m} m from ${destRes.destination}).`
              );
              remember.push(`🚌 ${direct.route_short_name || direct.route_name}`);
              remember.push(`${originBus.stop_name} → ${nearestBus.stop_name}`);
            } else if (transfer) {
              lines.push(
                `Your nearest verified bus stop is ${originBus.stop_name}.\nNo direct bus was found. Take a 2-bus route:\n1. Board Bus ${transfer.leg1_route} to ${transfer.transfer_stop}.\n2. Change to Bus ${transfer.leg2_route} and get down at ${nearestBus.stop_name} (~${nearestBus.distance_m} m from ${destRes.destination}).`
              );
              remember.push(`🚌 ${transfer.leg1_route} → ${transfer.transfer_stop}`);
              remember.push(`🔄 Change at ${transfer.transfer_stop}`);
              remember.push(`🚌 ${transfer.leg2_route} → ${nearestBus.stop_name}`);
            }
          }
        }
      } catch (_) {
        // Ignore GPS routing error and fall back to destination stops below
      }
    }

    if (lines.length === 0) {
      lines.push(`Verified transport stops near ${destRes.destination}:`);
      if (nearestBus && modePref !== "subway") {
        lines.push(`• Nearest MTC Bus Stop: ${nearestBus.stop_name} (~${nearestBus.distance_m} m away)`);
        remember.push(`🚌 Nearest stop: ${nearestBus.stop_name} (${nearestBus.distance_m} m)`);
      }
      if (nearestMetro && modePref !== "bus") {
        lines.push(`• Nearest CMRL Metro: ${nearestMetro.stop_name} (~${nearestMetro.distance_m} m away)`);
        remember.push(`🚇 Nearest metro: ${nearestMetro.stop_name} (${nearestMetro.distance_m} m)`);
      } else if (modePref === "subway" && !nearestMetro) {
        lines.push(`• No verified CMRL metro station is within walking range of ${destRes.destination}.`);
      }
      if (!userCoords) {
        lines.push(`\nTip: Click "📍 GPS" in the header to calculate routes from your live location.`);
      }
    }

    return { text: lines.join("\n"), remember };
  }

  async function sendQuestion(query) {
    const trimmed = query.trim();
    if (!trimmed) return;
    appendUserMessage(trimmed);
    chatInput.value = "";
    setStatus("Online • thinking...");

    try {
      if (isTransportQuery(trimmed)) {
        const transportAnswer = await handleTransportQuery(trimmed);
        if (transportAnswer) {
          appendBotMessage(transportAnswer.text, transportAnswer.remember);
          setStatus("Online • ready to help");
          return;
        }
      }

      const res = await fetch(`${API_BASE}query.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ question: trimmed, language: currentLang }),
      });
      const data = await res.json();
      let reply = data.answer || data.deterministic_answer || data.message || "";
      if (!reply && data.verified_facts) {
        if (typeof data.verified_facts === "string") {
          reply = data.verified_facts;
        } else if (Array.isArray(data.verified_facts)) {
          reply = data.verified_facts.map((f) => (typeof f === "string" ? f : JSON.stringify(f))).join("\n");
        } else if (typeof data.verified_facts === "object") {
          const vf = data.verified_facts;
          const parts = [];
          if (vf.name || data.topic) parts.push(`${vf.name || data.topic}:`);
          if (vf.overview) parts.push(vf.overview);
          if (vf.timings) parts.push(`Timings: ${vf.timings}`);
          if (vf.entry_fee) parts.push(`Entry Fee: ${vf.entry_fee}`);
          if (vf.how_to_reach) parts.push(`How to Reach: ${vf.how_to_reach}`);
          if (vf.nearby_attractions) parts.push(`Nearby: ${vf.nearby_attractions}`);
          if (parts.length === 0) {
            for (const [k, v] of Object.entries(vf)) {
              if (v !== null && v !== "" && k !== "id" && k !== "is_active") {
                parts.push(`${k}: ${v}`);
              }
            }
          }
          reply = parts.join("\n");
        }
      }
      if (!reply) {
        reply = "I couldn't find an answer for that right now.";
      }
      appendBotMessage(reply);
    } catch (err) {
      appendBotMessage("Unable to reach the TourCompanion backend. Ensure Apache & MySQL are running in XAMPP.");
    } finally {
      setStatus("Online • ready to help");
    }
  }

  document.getElementById("chatForm").addEventListener("submit", (e) => {
    e.preventDefault();
    sendQuestion(chatInput.value);
  });

  document.querySelectorAll(".chip").forEach((chip) => {
    chip.addEventListener("click", () => sendQuestion(chip.dataset.q));
  });

  // ------------------------------------------------------------------
  // Explore (56 Destinations + Travel Tips)
  // ------------------------------------------------------------------
  const destGrid = document.getElementById("destGrid");
  const destSearch = document.getElementById("destSearch");
  const destCategory = document.getElementById("destCategory");

  function renderDestinations() {
    const q = destSearch.value.trim().toLowerCase();
    const cat = destCategory.value;
    const filtered = allDestinations.filter((d) => {
      const matchCat = !cat || d.category === cat;
      const matchQ =
        !q ||
        d.name.toLowerCase().includes(q) ||
        (d.search_tags || "").toLowerCase().includes(q) ||
        (d.overview || "").toLowerCase().includes(q);
      return matchCat && matchQ;
    });

    destGrid.innerHTML = "";
    if (filtered.length === 0) {
      destGrid.innerHTML = `<div class="loading-box">No destinations matched your filter.</div>`;
      return;
    }

    filtered.forEach((d) => {
      const card = document.createElement("div");
      card.className = "dest-card";
      card.innerHTML = `
        <span class="pill">${escapeHtml(d.category || "Chennai")}</span>
        <h3>${escapeHtml(d.name)}</h3>
        <p>${escapeHtml((d.overview || "").slice(0, 120))}${(d.overview || "").length > 120 ? "..." : ""}</p>
      `;
      card.addEventListener("click", () => openDestModal(d));
      destGrid.appendChild(card);
    });
  }

  destSearch.addEventListener("input", renderDestinations);
  destCategory.addEventListener("change", renderDestinations);

  // Modal
  const destModal = document.getElementById("destModal");
  function openDestModal(d) {
    selectedModalDest = d;
    document.getElementById("modalCategory").textContent = d.category || "Chennai";
    document.getElementById("modalTitle").textContent = d.name;
    document.getElementById("modalOverview").textContent = d.overview || "";
    document.getElementById("modalTimings").textContent = d.timings || "Check locally";
    document.getElementById("modalFee").textContent = d.entry_fee || "Free / varies";
    document.getElementById("modalReach").textContent = d.how_to_reach || "Accessible via MTC & CMRL";
    document.getElementById("modalSafety").textContent = d.safety_tips || "Follow standard visitor precautions";
    destModal.classList.remove("hidden");
  }
  document.getElementById("closeModal").addEventListener("click", () => destModal.classList.add("hidden"));
  destModal.addEventListener("click", (e) => {
    if (e.target === destModal) destModal.classList.add("hidden");
  });
  document.getElementById("modalAskTransport").addEventListener("click", () => {
    if (!selectedModalDest) return;
    const name = selectedModalDest.name;
    destModal.classList.add("hidden");
    switchTab("chat");
    sendQuestion(`Which transport should I use to reach ${name}?`);
  });

  // ------------------------------------------------------------------
  // Useful Phrases
  // ------------------------------------------------------------------
  const phrasesGrid = document.getElementById("phrasesGrid");
  let phraseFilter = "All";

  function renderPhrases() {
    const items =
      phraseFilter === "All"
        ? allPhrases
        : allPhrases.filter((p) => (p.language || "").toLowerCase() === phraseFilter.toLowerCase());
    phrasesGrid.innerHTML = "";
    items.forEach((p) => {
      const card = document.createElement("div");
      card.className = "phrase-card";
      card.innerHTML = `
        <div>
          <span class="pill">${escapeHtml(p.language)} &bull; ${escapeHtml(p.category)}</span>
          <div class="phrase-text">${escapeHtml(p.phrase)}</div>
          <div class="phrase-meaning">${escapeHtml(p.meaning)}</div>
        </div>
        <button class="btn btn-primary" type="button">Speak</button>
      `;
      card.querySelector("button").addEventListener("click", () => speakText(p.phrase, p.language));
      phrasesGrid.appendChild(card);
    });
  }

  document.querySelectorAll("#phraseLangFilter .lang-btn").forEach((btn) => {
    btn.addEventListener("click", () => {
      document.querySelectorAll("#phraseLangFilter .lang-btn").forEach((b) => b.classList.remove("active"));
      btn.classList.add("active");
      phraseFilter = btn.dataset.plang;
      renderPhrases();
    });
  });

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  // ------------------------------------------------------------------
  // Initial Load from XAMPP PHP APIs
  // ------------------------------------------------------------------
  async function init() {
    try {
      const [destData, aliasData, tipsData, phrasesData] = await Promise.all([
        fetch(`${API_BASE}destinations.php`).then((r) => r.json()).catch(() => null),
        fetch(`${API_BASE}destination-aliases.php`).then((r) => r.json()).catch(() => null),
        fetch(`${API_BASE}travel-tips.php`).then((r) => r.json()).catch(() => null),
        fetch(`${API_BASE}useful-phrases.php`).then((r) => r.json()).catch(() => null),
      ]);

      if (destData && Array.isArray(destData.destinations)) {
        allDestinations = destData.destinations;
        const cats = [...new Set(allDestinations.map((d) => d.category).filter(Boolean))].sort();
        cats.forEach((c) => {
          const opt = document.createElement("option");
          opt.value = c;
          opt.textContent = c;
          destCategory.appendChild(opt);
        });
        renderDestinations();
      } else {
        destGrid.innerHTML = `<div class="loading-box">Could not load destinations from backend.</div>`;
      }

      if (aliasData && Array.isArray(aliasData.aliases)) {
        allAliases = aliasData.aliases;
      }

      if (tipsData && Array.isArray(tipsData.data)) {
        const tipsGrid = document.getElementById("tipsGrid");
        tipsGrid.innerHTML = "";
        tipsData.data.slice(0, 12).forEach((t) => {
          const div = document.createElement("div");
          div.className = "tip-card";
          div.innerHTML = `<strong>${escapeHtml(t.topic)}</strong><p class="muted" style="margin-top:6px;">${escapeHtml(t.answer)}</p>`;
          tipsGrid.appendChild(div);
        });
      }

      if (phrasesData && Array.isArray(phrasesData.data)) {
        allPhrases = phrasesData.data;
        renderPhrases();
      }
    } catch (e) {
      destGrid.innerHTML = `<div class="loading-box">Error connecting to TourCompanion API.</div>`;
    }
  }

  init();
})();
