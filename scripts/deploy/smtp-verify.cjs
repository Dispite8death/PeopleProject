'use strict';
// Offline DKIM verification of the one synthetic paused queue item. No DNS/network lookup is performed.
const fs = require('node:fs');
const dns = require('node:dns');
const path = require('node:path');
const assert = require('node:assert/strict');
const {DKIMObject, DKIMVerifyStream} = require('/opt/peopleproject-smtp/runtime/node_modules/haraka-plugin-dkim/lib/dkim');

const proposal = JSON.parse(fs.readFileSync('/etc/peopleproject/smtp/dns-proposal.json', 'utf8'));
const keyRecord = proposal.records.find(item => item.name === `${proposal.selector}._domainkey.${proposal.domain}`);
assert.ok(keyRecord);
dns.promises.resolveTxt = async lookup => {
  assert.equal(lookup, keyRecord.name);
  return [[keyRecord.value]];
};
DKIMObject.prototype.debug = () => {};
DKIMVerifyStream.prototype.debug = () => {};

function verify(message) {
  return new Promise((resolve, reject) => {
    const verifier = new DKIMVerifyStream({timeout: 3, allowed_time_skew: 60}, (error, result, signatures) => {
      if (error) return reject(error);
      resolve({result, signatures});
    });
    verifier.end(message);
  });
}

(async () => {
  const queue = '/var/lib/peopleproject-smtp/queue';
  const files = fs.readdirSync(queue).filter(name => !name.startsWith('.') && fs.statSync(path.join(queue, name)).isFile());
  assert.equal(files.length, 1);
  const file = fs.readFileSync(path.join(queue, files[0]));
  const message = file.subarray(file.readUInt32BE(0) + 4);
  const result = await verify(message);
  assert.equal(result.result, 'pass');
  assert.ok(result.signatures.some(signature => signature.domain === proposal.domain && signature.selector === proposal.selector && signature.result === 'pass'));
  const tampered = Buffer.from(message);
  tampered[tampered.length - 5] ^= 1;
  const tamperResult = await verify(tampered);
  assert.notEqual(tamperResult.result, 'pass');
  const summary = {offlineDkimSignature: 'pass', tamperedBodyRejected: true, domain: proposal.domain, selector: proposal.selector, publicKeySource: 'local DNS proposal (not published DNS)', externalDeliveryVerified: false, queueFiles: files.length};
  fs.writeFileSync('/etc/peopleproject/smtp/dkim-verification.json', JSON.stringify(summary, null, 2) + '\n', {mode: 0o600});
  console.log(JSON.stringify(summary));
})().catch(error => {console.error(error.message); process.exitCode = 1;});
