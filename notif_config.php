<?php
/**
 * EduSchedule — Notification Configuration
 * ===========================================
 *
 * HOW TO SET UP (2 steps only):
 * ──────────────────────────────────────────
 * 1. GMAIL APP PASSWORD:
 *    a) Go to https://myaccount.google.com/security
 *    b) Enable 2-Step Verification
 *    c) Go to https://myaccount.google.com/apppasswords
 *    d) Create App Password → Mail → Windows Computer → Generate
 *    e) Paste the 16-char password below
 *
 * 2. WHATSAPP via Twilio Sandbox (Free — works in India):
 *    a) Sign up FREE at https://www.twilio.com/try-twilio
 *    b) Go to Console → Messaging → Try it out → Send a WhatsApp message
 *    c) Note your Account SID, Auth Token, and the sandbox number
 *    d) On EACH phone that should receive messages:
 *       Open WhatsApp → message +1 415 523 8886 with the join code shown
 *       e.g. "join bright-parrot" (your code shown on Twilio console)
 *    e) Paste credentials below
 *
 * ──────────────────────────────────────────
 */

// ── Gmail SMTP ─────────────────────────────────────────────────────────────
define('SMTP_SENDER_EMAIL', 'ramanjaneyaalavala@gmail.com');
define('SMTP_SENDER_NAME',  'EduSchedule Portal');
define('SMTP_APP_PASSWORD', '');  // ← Paste 16-char Gmail App Password here

// ── CallMeBot WhatsApp (Free & Simple) ──────────────────────────────────
// To get the API key for a number:
// 1. Add +34 693 05 91 19 to your Phone Contacts
// 2. Send "I allow callmebot to send me messages" via WhatsApp
// 3. The bot will reply with your API Key
define('CALLMEBOT_TEACHER_APIKEY', '');  // ← API key for teacher's phone
define('CALLMEBOT_STUDENT_APIKEY', '');  // ← API key for student's phone

// Phone numbers to receive WhatsApp (with country code)
define('WA_TEACHER_PHONE', '+918766221037');  // Dr. Ananya Sharma
define('WA_STUDENT_PHONE', '+919154717069');  // Rohan Kapoor CS22B001
