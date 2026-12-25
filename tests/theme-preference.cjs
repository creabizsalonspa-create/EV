// Execute the shipped theme runtime with controllable browser interfaces.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");
const source = fs.readFileSync("services/business-api/public/theme.js", "utf8");
function fixture({saved = null, dark = false, denied = false, mediaMode = "modern"} = {}) {
  let current = saved, unavailable = denied, writes = 0, mediaChanged;
  const storage = {
    getItem() { if (unavailable) throw Error("denied"); return current; },
    setItem(_, value) { if (unavailable) throw Error("denied"); current = value; writes++; },
  };
  const controlEvents = {}, documentEvents = {}, windowEvents = {};
  const control = {value: "", addEventListener: (k, fn) => controlEvents[k] = fn};
  const media = {matches: dark};
  if (mediaMode === "modern") media.addEventListener = (_, fn) => mediaChanged = fn;
  if (mediaMode === "legacy") media.addListener = fn => mediaChanged = fn;
  const window = {addEventListener: (k, fn) => windowEvents[k] = fn};
  if (mediaMode !== "missing") window.matchMedia = () => {
    if (mediaMode === "throw") throw Error("unavailable");
    return media;
  };
  const document = {documentElement: {dataset: {}},
    getElementById: () => control, addEventListener: (k, fn) => documentEvents[k] = fn};
  vm.runInNewContext(source, {window, document, localStorage: storage});
  documentEvents.DOMContentLoaded();
  return {theme: () => document.documentElement.dataset.theme, control,
    change: value => controlEvents.change({target: {value}}),
    system: value => {media.matches = value; mediaChanged?.();},
    persisted: value => {current = value;},
    notify: (key, newValue, area = storage) => windowEvents.storage({key, newValue, storageArea: area}),
    deny: value => {unavailable = value;}, writes: () => writes};
}
const a = fixture({saved:"dark"});
assert.equal(a.theme(),"dark");
assert.equal(a.control.value,"dark");
a.system(false);
assert.equal(a.theme(),"dark");
a.persisted("light");
a.notify("creabiz.theme","dark"); // delayed event: current storage wins
assert.equal(a.theme(),"light");
a.notify("creabiz.theme","system",{}); // unrelated storage area
assert.equal(a.control.value,"light");
a.persisted(null);
a.notify("unrelated","system");
assert.equal(a.theme(),"light");
a.notify(null,null);
assert.equal(a.control.value,"system");
a.system(true);
assert.equal(a.theme(),"dark");
a.change("light");
assert.equal(a.writes(),1);
a.deny(true);
a.notify(null,null);
assert.equal(a.theme(),"light");
a.change("dark");
assert.equal(a.theme(),"dark");
assert.equal(a.writes(),1);
for(const mode of ["missing","throw","legacy"]){
  const b=fixture({mediaMode:mode,denied:true});
  assert.equal(b.theme(),"light");
  b.change("dark");assert.equal(b.theme(),"dark");
  b.change("system");
  b.system(true);
  assert.equal(b.theme(),mode==="legacy"?"dark":"light");
}
console.log("PASS: browser theme storage authority, system media and denied storage.");
