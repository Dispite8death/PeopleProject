'use strict'

const crypto = require('node:crypto')

exports.validate_policy = function (policy) {
  return policy && ['username', 'password', 'fromAddress'].every(key => typeof policy[key] === 'string' && policy[key].length > 0)
    && Array.isArray(policy.allowedRecipients)
    && policy.allowedRecipients.every(value => typeof value === 'string' && value.includes('@') && !/[\r\n\0]/.test(value))
}

// One local application identity. No public listener, catch-all, inbound mailbox or unauthenticated relay.
exports.register = function () {
  this.inherits('auth/auth_base')
  this.blankout_password = true
  this.policy = this.config.get('peopleproject.json', 'json')
  if (!this.validate_policy(this.policy)) {
    throw new Error('LOCAL_SMTP_POLICY_INVALID')
  }
  this.register_hook('mail', 'require_submission', -100)
  this.register_hook('rcpt', 'allow_recipient', -100)
  this.register_hook('data', 'require_submission', -100)
}

exports.hook_capabilities = function (next, connection) {
  // Unlike auth/flat_file, even loopback never receives a plaintext AUTH exemption.
  if (!connection.tls.enabled) {
    delete connection.notes.allowed_auth_methods
    return next()
  }
  connection.capabilities.push('AUTH PLAIN LOGIN')
  connection.notes.allowed_auth_methods = ['PLAIN', 'LOGIN']
  next()
}

exports.check_plain_passwd = function (connection, user, password, callback) {
  if (!connection.tls.enabled || user !== this.policy.username) return callback(false)
  const supplied = crypto.createHash('sha256').update(String(password)).digest()
  const expected = crypto.createHash('sha256').update(this.policy.password).digest()
  callback(crypto.timingSafeEqual(supplied, expected))
}

exports.require_submission = function (next, connection, params) {
  if (!connection.tls.enabled) return next(DENY, 'TLS required')
  if (!connection.relaying || connection.notes.auth_user !== this.policy.username) return next(DENY, 'Authentication required')
  if (params && (typeof params[0]?.address !== 'string' || params[0].address.toLowerCase() !== this.policy.fromAddress.toLowerCase())) {
    return next(DENY, 'Sender is not allowed')
  }
  next()
}

exports.allow_recipient = function (next, connection, params) {
  if (!connection.tls.enabled || !connection.relaying || connection.notes.auth_user !== this.policy.username) {
    return next(DENY, 'Authentication required')
  }
  if (typeof params?.[0]?.address !== 'string') return next(DENY, 'Invalid recipient')
  const address = params[0].address.toLowerCase()
  if (!this.policy.allowedRecipients.some(value => String(value).toLowerCase() === address)) {
    return next(DENY, 'Recipient is not allowed')
  }
  next(OK)
}
