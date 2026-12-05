const fs=require("node:fs"),vm=require("node:vm"),assert=require("node:assert/strict");
const source=fs.readFileSync("assets/js/admin/club-reports.js","utf8");
const ctx={URL,Blob,TextEncoder,Uint8Array,DataView};vm.createContext(ctx);
vm.runInContext(source.replace(/init\(\);\s*\}\)\(\);/,"globalThis.test={zip,crc32,safeURL};})();"),ctx);
assert.equal(ctx.test.safeURL("javascript:alert(1)"),null);
assert.equal(ctx.test.safeURL("https://a:b@chess.com"),null);
assert.equal(ctx.test.safeURL("https://www.chess.com/member/test"),"https://www.chess.com/member/test");
(async()=>{const z=ctx.test.zip([["announcement.html",new TextEncoder().encode("<p>Test</p>")],["chart-1.png",new Uint8Array([137,80,78,71])]]);fs.writeFileSync("/tmp/crg-export-test.zip",Buffer.from(await z.arrayBuffer()));console.log("PASS: URL validation and ZIP creation");})().catch(e=>{console.error(e);process.exitCode=1;});
