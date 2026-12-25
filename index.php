<?php
/**
 * Browser screen for the API: browse, search, sort, add, edit and delete.
 * It only talks to api.php, so it can do exactly what the logged-in user may
 * do. Not wanted in production? Delete this file; the API does not need it.
 */
$nonce = base64_encode(random_bytes(16));
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; form-action 'none'; " .
    "base-uri 'none'; frame-ancestors 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MySQL-JSONify</title>
<style nonce="<?= $nonce ?>">
:root { color-scheme: light dark; --bg:#f4f6f5; --panel:#fff; --ink:#17231f; --soft:#5a6963; --line:#d8dfdc;
  --accent:#0b6b57; --on:#fff; --bad:#b3261e; --hover:#edf3f1; }
@media (prefers-color-scheme: dark) { :root { --bg:#111816; --panel:#1a2320; --ink:#e6edea; --soft:#9aaba4;
  --line:#2f3b37; --accent:#5cc9ad; --on:#0d1613; --bad:#ff9a91; --hover:#222d29; } }
* { box-sizing:border-box; }
[hidden] { display:none !important; }
body { margin:0; background:var(--bg); color:var(--ink); font:16px/1.5 system-ui,sans-serif; }
header { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem 1rem; padding:.75rem 1.25rem;
  background:var(--panel); border-bottom:1px solid var(--line); }
h1 { font-size:1.05rem; margin:0; margin-right:auto; }
main { max-width:1200px; margin:0 auto; padding:1.25rem; }
button, input, select, textarea { font:inherit; color:inherit; border:1px solid var(--line); border-radius:6px;
  background:var(--panel); padding:.45rem .75rem; min-height:2.5rem; }
button { cursor:pointer; } button:hover:not(:disabled) { background:var(--hover); }
button:disabled { opacity:.45; cursor:default; }
button.main { background:var(--accent); border-color:var(--accent); color:var(--on); }
button.main:hover { background:var(--accent); filter:brightness(1.08); }
button.danger { color:var(--bad); }
:focus-visible { outline:2px solid var(--accent); outline-offset:2px; }
nav { display:flex; flex-wrap:wrap; gap:.4rem; margin-bottom:1rem; }
nav button[aria-current=true] { border-color:var(--accent); color:var(--accent); font-weight:600; }
.bar { display:flex; flex-wrap:wrap; gap:.5rem; margin-bottom:.75rem; }
.bar input { flex:1 1 14rem; }
.scroll { overflow-x:auto; background:var(--panel); border:1px solid var(--line); border-radius:8px; }
table { border-collapse:collapse; width:100%; }
th, td { text-align:left; padding:.5rem .85rem; border-bottom:1px solid var(--line); vertical-align:top; }
tbody tr:last-child td { border-bottom:0; } tbody tr:hover { background:var(--hover); }
th { padding:0; white-space:nowrap; }
th button { border:0; background:none; width:100%; text-align:left; font-weight:600; padding:.5rem .85rem; }
td { max-width:24rem; overflow-wrap:break-word; } td.num { text-align:right; font-variant-numeric:tabular-nums; }
th.num button { text-align:right; }
td.act { white-space:nowrap; text-align:right; } td.act button { min-height:2rem; padding:.15rem .6rem; margin-left:.3rem; }
.soft { color:var(--soft); } .empty { padding:2rem; text-align:center; }
footer { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem .75rem; margin-top:.75rem; }
footer code { flex-basis:100%; overflow-wrap:anywhere; font-size:.85rem; color:var(--soft); }
#msg { padding:.6rem .85rem; border:1px solid var(--line); border-left:4px solid var(--accent); border-radius:6px;
  background:var(--panel); margin:0 0 1rem; } #msg.bad { border-left-color:var(--bad); }
dialog { width:min(30rem,calc(100vw - 2rem)); border:1px solid var(--line); border-radius:10px;
  background:var(--panel); color:var(--ink); padding:1.25rem; }
dialog::backdrop { background:rgb(0 0 0 / .45); }
dialog h2 { font-size:1.1rem; margin:0 0 1rem; }
label { display:block; margin-bottom:.85rem; font-weight:600; font-size:.92rem; }
label input:not([type=checkbox]), label textarea, label select { display:block; width:100%; margin-top:.25rem; font-weight:400; }
label small { font-weight:400; color:var(--soft); }
fieldset { border:1px solid var(--line); border-radius:6px; margin:0 0 .85rem; padding:.4rem .75rem; }
legend { font-weight:600; font-size:.92rem; }
fieldset label { display:inline-flex; align-items:center; gap:.35rem; margin:0 1rem .35rem 0; font-weight:400; }
.end { display:flex; justify-content:flex-end; gap:.5rem; } .err { color:var(--bad); margin:0 0 .85rem; }
</style>
</head>
<body>
<header>
  <h1>MySQL-JSONify</h1>
  <span id="who" class="soft"></span>
  <button id="login" type="button" hidden></button>
  <button id="logout" type="button" hidden></button>
</header>
<main>
  <p id="msg" role="status" hidden></p>
  <nav id="tabs"></nav>
  <section id="view" hidden>
    <div class="bar">
      <input id="search" type="search">
      <button id="add" type="button" class="main"></button>
    </div>
    <div class="scroll"><table><thead><tr id="head"></tr></thead><tbody id="rows"></tbody></table>
      <p id="empty" class="soft empty" hidden></p></div>
    <footer>
      <button id="prev" type="button"></button><span id="page" class="soft"></span>
      <button id="next" type="button"></button><code id="url"></code>
    </footer>
  </section>
</main>
<dialog id="dialog"><form id="form" novalidate>
  <h2 id="title"></h2><div id="fields"></div><p id="error" class="err" role="alert" hidden></p>
  <div class="end"><button type="button" id="cancel"></button><button class="main" id="ok"></button></div>
</form></dialog>
<script nonce="<?= $nonce ?>">
(function () {
"use strict";
var tr = {
  login:"Giriş yap", logout:"Çıkış", user:"Kullanıcı adı", pass:"Şifre", search:"Tabloda ara", add:"Yeni kayıt",
  edit:"Düzenle", del:"Sil", cancel:"Vazgeç", save:"Kaydet", prev:"Önceki", next:"Sonraki", page:"Sayfa {0} / {1}, {2} kayıt",
  none:"Kayıt bulunamadı.", noTables:"Görebileceğiniz tablo yok. Giriş yapmayı deneyin.", sure:"{0} numaralı kayıt silinsin mi? Bu işlem geri alınamaz.",
  saved:"Kaydedildi.", deleted:"Silindi.", keep:"boş bırakılırsa değişmez", required:"zorunlu", expired:"Oturum sona erdi, yeniden giriş yapın.",
  offline:"Sunucuya ulaşılamadı.", empty:"(boş)", auto:"Boş bırakılırsa varsayılan değer kullanılır"
}, en = {
  login:"Log in", logout:"Log out", user:"Username", pass:"Password", search:"Search this table", add:"Add row",
  edit:"Edit", del:"Delete", cancel:"Cancel", save:"Save", prev:"Previous", next:"Next", page:"Page {0} of {1}, {2} rows",
  none:"No rows found.", noTables:"There are no tables you can see. Try logging in.", sure:"Delete row {0}? This cannot be undone.",
  saved:"Saved.", deleted:"Deleted.", keep:"leave empty to keep", required:"required", expired:"Your session ended, please log in again.",
  offline:"Could not reach the server.", empty:"(empty)", auto:"Leave empty for the default value"
};
var errorsTr = {
  "Invalid username or password":"Kullanıcı adı veya şifre yanlış.", "Username and password are required":"Kullanıcı adı ve şifre gerekli.",
  "Too many login attempts, try again later":"Çok fazla hatalı deneme yapıldı. Bir süre sonra yeniden deneyin.",
  "Not found":"Kayıt bulunamadı veya size ait değil.", "A row with this unique value already exists":"Bu değerle bir kayıt zaten var.",
  "Other rows still refer to this row":"Başka kayıtlar bu kaydı kullanıyor.", "A referenced row does not exist":"Bağlantı verilen kayıt yok.",
  "A required field is empty":"Zorunlu bir alan boş.", "A required field is missing":"Zorunlu bir alan eksik.", "A value is too long":"Bir değer çok uzun.",
  "A number is out of range":"Bir sayı izin verilen aralığın dışında.", "A value has the wrong format":"Bir değerin biçimi yanlış.",
  "Server is not configured yet (see the PHP error log)":"Sunucu henüz ayarlanmamış. PHP hata kaydına bakın.",
  "Service temporarily unavailable":"Veritabanına şu anda ulaşılamıyor.", "No valid fields were sent":"Kaydedilecek bir değer girilmedi.",
  "You are not allowed to write these fields":"Bu alanları değiştirme yetkiniz yok.",
  "You are not allowed to select here":"Bunu görme yetkiniz yok.", "You are not allowed to insert here":"Buraya ekleme yetkiniz yok.",
  "You are not allowed to update here":"Burayı değiştirme yetkiniz yok.", "You are not allowed to delete here":"Buradan silme yetkiniz yok."
};
var turkish = /^tr\b/i.test(navigator.language || ""), words = turkish ? tr : en;
document.documentElement.lang = turkish ? "tr" : "en";
function t(key) { var a = arguments; return words[key].replace(/\{(\d)\}/g, function (_, i) { return a[+i + 1]; }); }
function $(id) { return document.getElementById(id); }
function el(tag, props, kids) { var n = Object.assign(document.createElement(tag), props || {}); (kids || []).forEach(function (k) { n.append(k); }); return n; }

var store = { get: function () { try { return JSON.parse(sessionStorage.getItem("jsonify")); } catch (e) { return null; } },
  set: function (v) { try { v ? sessionStorage.setItem("jsonify", JSON.stringify(v)) : sessionStorage.removeItem("jsonify"); } catch (e) {} } };
var session = store.get(), tables = [], current = null, state = {}, run = 0, onSubmit = null;
var numeric = /int|decimal|float|double|year/;

async function call(method, path, body) {
  var headers = {}, res, data;
  if (session) headers.Authorization = "Bearer " + session.token;
  if (body) headers["Content-Type"] = "application/json";
  try {
    res = await fetch("api.php/" + path, { method: method, headers: headers, body: body && JSON.stringify(body) });
    data = await res.json();
  } catch (e) { throw new Error(t("offline")); }
  if (res.status === 401 && session && path !== "login") {
    setSession(null); if ($("dialog").open) $("dialog").close();
    await loadTables(); throw new Error(t("expired"));
  }
  if (!res.ok) throw new Error((turkish && errorsTr[data.error]) || data.error || res.status);
  return data;
}
function say(text, bad) { $("msg").textContent = text || ""; $("msg").hidden = !text; $("msg").className = bad ? "bad" : ""; }
function guard(fn) { return function () { return fn.apply(null, arguments).catch(function (e) { say(e.message, true); }); }; }
function setSession(value) {
  session = value; store.set(value);
  $("who").textContent = value ? value.username : ""; $("login").hidden = !!value; $("logout").hidden = !value;
}
function can(op) { return current.operations.indexOf(op) >= 0; }
// "own" rights: the server decides, this only hides buttons that cannot work.
function ownRow(row) {
  return !state.ownIds || state.ownIds.map(String).indexOf(String(row[current.id])) >= 0;
}
function updatable(row) {
  return current.columns.filter(function (c) { return c.update === "all" || (c.update === "own" && ownRow(row)); });
}

async function loadTables() {
  var spec = await call("GET", "openapi.json"), old = current && current.path;
  tables = Object.values(spec.paths).map(function (p) { return p["x-table"]; }).filter(function (x) { return x && x.menu !== false && x.operations.indexOf("select") >= 0; });
  $("tabs").replaceChildren.apply($("tabs"), tables.map(function (x) {
    return el("button", { type: "button", textContent: x.title, onclick: guard(function () { say(); return open(x); }) });
  }));
  $("view").hidden = !tables.length;
  if (!tables.length) { current = null; say(t("noTables")); return; }
  await open(tables.find(function (x) { return x.path === old; }) || tables[0]);
}
async function open(table) {
  current = table; state = { page: 1, sort: "", dir: "asc" }; $("search").value = "";
  Array.prototype.forEach.call($("tabs").children, function (b) { b.setAttribute("aria-current", b.textContent === table.title); });
  $("add").hidden = !can("insert");
  await refresh();
}
async function refresh() {
  var mine = ++run, q = new URLSearchParams({ limit: 20, page: state.page });
  if (state.sort) q.set("order", state.sort + "," + state.dir);
  if ($("search").value) q.set("search", $("search").value);
  var path = encodeURIComponent(current.path) + "?" + q, table = current, data = await call("GET", path);
  if (mine !== run) return; // a newer request has replaced this one
  state.ownIds = data.info.ownIds;
  if (state.page > 1 && !data.data.length) { state.page = Math.max(1, data.info.numberOfPages); return refresh(); }
  var cols = table.columns.filter(function (c) { return c.visible; });
  var actions = table.id && (can("update") || can("delete"));
  $("head").replaceChildren.apply($("head"), cols.map(function (c) {
    if (!c.sortable) return el("th", { scope: "col" }, [el("button", { type: "button", textContent: c.label, disabled: true })]);
    var on = state.sort === c.name, th = el("th", { scope: "col", className: numeric.test(c.type) ? "num" : "" }, [
      el("button", { type: "button", textContent: c.label + (on ? (state.dir === "asc" ? " ↑" : " ↓") : ""), onclick: guard(function () {
        state.dir = on && state.dir === "asc" ? "desc" : "asc"; state.sort = c.name; state.page = 1; return refresh(); }) })]);
    if (on) th.setAttribute("aria-sort", state.dir === "asc" ? "ascending" : "descending");
    return th;
  }).concat(actions ? [el("th")] : []));
  $("rows").replaceChildren.apply($("rows"), data.data.map(function (row) {
    var cells = cols.map(function (c) {
      var v = shown(c, row[c.name]);
      return el("td", { textContent: v === null ? "NULL" : v === undefined ? "—" : v,
        className: (!c.choices && numeric.test(c.type) ? "num " : "") + (v === null ? "soft" : "") });
    });
    if (actions) cells.push(el("td", { className: "act" }, [].concat(
      can("update") && updatable(row).length ? [el("button", { type: "button", textContent: t("edit"), onclick: function () { edit(row); } })] : [],
      can("delete") && (table.deleteScope === "all" || ownRow(row)) ? [el("button", { type: "button", className: "danger", textContent: t("del"), onclick: function () { remove(row); } })] : [])));
    return el("tr", {}, cells);
  }));
  $("empty").hidden = data.data.length > 0;
  var pages = Math.max(1, data.info.numberOfPages);
  $("page").textContent = t("page", data.info.page, pages, data.info.rowCount);
  $("prev").disabled = data.info.page <= 1; $("next").disabled = data.info.page >= pages;
  $("url").textContent = "GET api.php/" + path;
}

// Ids are shown by the name of what they point to; lists as "a, b".
function shown(c, v) {
  if (/_values$/.test(c.name) && typeof v === "string" && v.charAt(0) === "{") {
    try { return Object.entries(JSON.parse(v)).map(function (e) { return e[0] + ": " + e[1]; }).join(", "); } catch (e) {}
  }
  if (Array.isArray(v)) return v.join(", ");
  if (c.choices && !c.multiple && v !== null && v !== undefined) {
    var hit = c.choices.find(function (o) { return String(o.id) === String(v); });
    if (hit) return hit.label;
  }
  return v;
}
function ask(title, fields, okText, submit) {
  $("title").textContent = title; $("fields").replaceChildren.apply($("fields"), fields);
  $("ok").textContent = okText; $("error").hidden = true; onSubmit = submit; $("dialog").showModal();
}
$("form").onsubmit = async function (event) {
  event.preventDefault(); $("ok").disabled = true;
  try { await onSubmit(); $("dialog").close(); $("fields").replaceChildren(); }
  catch (e) { $("error").textContent = e.message; $("error").hidden = false; }
  $("ok").disabled = false;
};
function rowPath(row) { return encodeURIComponent(current.path) + "/" + encodeURIComponent(row[current.id]); }
function edit(row) {
  var inputs = {};
  var usable = row ? updatable(row) : current.columns.filter(function (c) { return c.insertable; });
  var fields = usable.map(function (c) {
    var value = row ? row[c.name] : undefined;
    if (c.multiple && c.choices) {
      var chosen = value || [];
      var boxes = c.choices.map(function (o) {
        return el("input", { type: "checkbox", value: String(o.label), checked: chosen.indexOf(o.label) >= 0 });
      });
      inputs[c.name] = { col: c, old: JSON.stringify(chosen.slice().sort()), read: function () {
        return boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
      } };
      return el("fieldset", {}, [el("legend", { textContent: c.label })].concat(boxes.map(function (b) {
        return el("label", {}, [b, b.value]);
      })));
    }
    var old = row && !c.secret && value !== null && value !== undefined ? String(Array.isArray(value) ? value.join(",") : value) : "";
    var choices = c.choices ? c.choices.map(function (o) { return [String(o.id), o.label]; })
      : c.options ? c.options.map(function (o) { return [o, o]; }) : null;
    var input;
    if (choices) {
      input = el("select", { name: c.name }, [el("option", { value: "", textContent: t("empty") })].concat(
        choices.map(function (o) { return el("option", { value: o[0], textContent: o[1] }); })));
      input.value = old;
    } else input = el(/text/.test(c.type) ? "textarea" : "input", { value: old, name: c.name });
    if (c.secret) { input.type = "password"; input.autocomplete = "new-password"; }
    if (numeric.test(c.type)) input.inputMode = "decimal";
    inputs[c.name] = { col: c, old: old, read: function () { return input.value; } };
    var note = c.secret && row ? t("keep") : c.required ? t("required") : row ? "" : t("auto");
    return el("label", {}, [c.label + " ", el("small", { textContent: note }), input]);
  });
  ask(row ? t("edit") : t("add"), fields, t("save"), async function () {
    var body = {};
    Object.keys(inputs).forEach(function (name) {
      var f = inputs[name], v = f.read();
      if (Array.isArray(v)) {
        if (row ? JSON.stringify(v.slice().sort()) !== f.old : v.length) body[name] = v;
      } else if (row ? v !== f.old : (v !== "" || (f.col.required && !f.col.secret)))
        body[name] = v === "" && f.col.nullable ? null : v;
    });
    if (row && !Object.keys(body).length) return;
    await call(row ? "PATCH" : "POST", row ? rowPath(row) : encodeURIComponent(current.path), body);
    say(t("saved")); await refresh();
  });
}
function remove(row) {
  ask(t("del"), [el("p", { textContent: t("sure", row[current.id]) })], t("del"), async function () {
    await call("DELETE", rowPath(row)); say(t("deleted")); await refresh();
  });
}
$("login").onclick = function () {
  var user = el("input", { autocomplete: "username", autocapitalize: "none" }), pass = el("input", { type: "password", autocomplete: "current-password" });
  ask(t("login"), [el("label", {}, [t("user"), user]), el("label", {}, [t("pass"), pass])], t("login"), async function () {
    var data = await call("POST", "login", { username: user.value, password: pass.value });
    setSession({ token: data.info.login.token, username: data.info.login.username, userId: data.info.login.userId }); say(); await loadTables();
  });
};
$("logout").onclick = guard(function () { setSession(null); say(); return loadTables(); });
$("cancel").onclick = function () { $("dialog").close(); $("fields").replaceChildren(); };
$("add").onclick = function () { edit(null); };
$("prev").onclick = guard(function () { state.page--; return refresh(); });
$("next").onclick = guard(function () { state.page++; return refresh(); });
var timer; $("search").oninput = function () { clearTimeout(timer); timer = setTimeout(guard(function () { state.page = 1; return refresh(); }), 250); };
["login", "logout", "add", "cancel", "prev", "next"].forEach(function (id) { $(id).textContent = t(id); });
$("search").placeholder = t("search"); $("search").setAttribute("aria-label", t("search")); $("empty").textContent = t("none");
setSession(session); guard(loadTables)();
})();
</script>
</body>
</html>
