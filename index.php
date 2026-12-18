<?php
declare(strict_types=1);
require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/includes/session.php';

$isLoggedIn = !empty($_SESSION['user_id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Banam Khata — Distribution &amp; Accounting ERP</title>
  <link rel="icon" type="image/svg+xml" href="<?= BASE_URL ?>/assets/img/logo.svg" />
  <link rel="alternate icon" type="image/png" href="<?= BASE_URL ?>/assets/img/logo.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet" />
  <style>
    /* ============================================
       DESIGN TOKENS
       ============================================ */
    :root {
      --white: #ffffff;
      --paper: #f7f5f0;
      --paper-2: #f2efe8;
      --near-black: #121212;
      --ink: #1a1a1a;
      --gold: #A07302;
      --gold-soft: #c89a2e;
      --gold-wash: rgba(160, 115, 2, 0.08);
      --gold-border: rgba(160, 115, 2, 0.25);
      --warm-gray: #6f6a61;
      --warm-gray-light: #a8a29a;
      --border-cream: #e8e4da;
      --border-dark: #2a2a2a;
      --serif: 'DM Serif Display', Georgia, 'Times New Roman', serif;
      --sans: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
      --radius-sm: 8px;
      --radius-md: 12px;
      --radius-lg: 20px;
      --radius-xl: 28px;
      --shadow-whisper: 0 4px 24px rgba(18, 18, 18, 0.04);
      --max-width: 1180px;
      --section-pad: 96px;
    }

    *,
    *::before,
    *::after {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    html {
      scroll-behavior: smooth;
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
    }

    body {
      font-family: var(--sans);
      background-color: var(--white);
      color: var(--ink);
      font-size: 16px;
      line-height: 1.6;
      overflow-x: hidden;
    }

    [hidden] { display: none !important; }

    body::after {
      content: '';
      position: fixed;
      inset: 0;
      pointer-events: none;
      z-index: 9998;
      opacity: 0.025;
      background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
    }

    img, svg { display: block; max-width: 100%; }
    a { color: inherit; text-decoration: none; }
    button { font-family: inherit; cursor: pointer; border: none; background: none; }

    .container {
      width: 100%;
      max-width: var(--max-width);
      margin: 0 auto;
      padding: 0 28px;
    }

    .section { padding: var(--section-pad) 0; position: relative; }
    .section--white { background-color: var(--white); }

    .overline {
      font-family: var(--sans);
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.16em;
      text-transform: uppercase;
      color: var(--gold);
      margin-bottom: 16px;
      display: inline-block;
    }

    .display {
      font-family: var(--serif);
      font-weight: 400;
      font-size: clamp(2.6rem, 5.5vw, 4.2rem);
      line-height: 1.08;
      letter-spacing: -0.02em;
    }

    .heading-lg {
      font-family: var(--serif);
      font-weight: 400;
      font-size: clamp(2rem, 3.8vw, 2.9rem);
      line-height: 1.12;
      letter-spacing: -0.015em;
    }

    .body-lg {
      font-size: 1.05rem;
      line-height: 1.7;
      color: var(--warm-gray);
    }

    /* ============================================
       BUTTONS
       ============================================ */
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      font-family: var(--sans);
      font-weight: 500;
      font-size: 0.9rem;
      line-height: 1;
      padding: 13px 24px;
      border-radius: var(--radius-md);
      transition: all 0.25s cubic-bezier(0.22, 1, 0.36, 1);
      white-space: nowrap;
    }

    .btn--primary {
      background-color: var(--near-black);
      color: var(--paper);
      box-shadow: 0 0 0 1px var(--near-black);
    }
    .btn--primary:hover {
      background-color: #2a2a2a;
      box-shadow: 0 0 0 1px #2a2a2a;
      transform: translateY(-1px);
    }

    .btn--gold {
      background-color: var(--gold);
      color: var(--white);
      box-shadow: 0 0 0 1px var(--gold);
    }
    .btn--gold:hover {
      background-color: #8a6301;
      box-shadow: 0 0 0 1px #8a6301;
      transform: translateY(-1px);
    }

    .btn--ghost {
      background: transparent;
      color: var(--ink);
      box-shadow: 0 0 0 1px var(--border-cream);
    }
    .btn--ghost:hover {
      background: var(--paper);
      box-shadow: 0 0 0 1px var(--border-cream);
    }

    .btn--sm { padding: 10px 18px; font-size: 0.82rem; border-radius: var(--radius-sm); }
    .btn--lg { padding: 15px 30px; font-size: 0.95rem; }

    /* ============================================
       NAVIGATION
       ============================================ */
    .nav {
      position: fixed;
      top: 0;
      left: 0;
      right: 0;
      z-index: 1000;
      background: rgba(255, 255, 255, 0.86);
      backdrop-filter: blur(18px);
      -webkit-backdrop-filter: blur(18px);
      border-bottom: 1px solid var(--border-cream);
      transition: background 0.3s ease, box-shadow 0.3s ease;
    }

    .nav.is-scrolled {
      background: rgba(255, 255, 255, 0.96);
      box-shadow: 0 4px 24px rgba(18, 18, 18, 0.06);
    }

    .nav__inner {
      display: flex;
      align-items: center;
      justify-content: space-between;
      height: 68px;
    }

    .nav__brand {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      font-family: var(--serif);
      font-size: 1.3rem;
      letter-spacing: 0.01em;
    }

    .nav__mark {
      width: 32px;
      height: 32px;
      border-radius: 50%;
      background: var(--near-black);
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--gold-soft);
      font-family: var(--serif);
      font-size: 0.85rem;
      letter-spacing: 0.03em;
    }

    .nav__links {
      display: none;
      align-items: center;
      gap: 20px;
      list-style: none;
    }

    .nav__links a {
      font-size: 0.9rem;
      font-weight: 500;
      color: var(--ink);
    }

    .nav__actions { display: flex; align-items: center; gap: 12px; }

    .nav__toggle {
      display: none;
      flex-direction: column;
      gap: 5px;
      padding: 6px;
    }
    .nav__toggle span {
      width: 22px;
      height: 1.5px;
      background: var(--ink);
      border-radius: 2px;
      transition: all 0.25s ease;
    }
    .nav--open .nav__toggle span:nth-child(1) { transform: translateY(6.5px) rotate(45deg); }
    .nav--open .nav__toggle span:nth-child(2) { opacity: 0; }
    .nav--open .nav__toggle span:nth-child(3) { transform: translateY(-6.5px) rotate(-45deg); }

    /* ============================================
       HERO
       ============================================ */
    .hero {
      padding: 138px 0 84px;
      background: var(--white);
      position: relative;
      overflow: hidden;
    }

    .hero::before {
      content: '';
      position: absolute;
      top: -240px;
      right: -160px;
      width: 640px;
      height: 640px;
      border-radius: 50%;
      background: radial-gradient(circle, rgba(160, 115, 2, 0.05) 0%, transparent 68%);
      pointer-events: none;
    }

    .hero__grid {
      display: grid;
      grid-template-columns: 1fr 0.92fr;
      gap: 56px;
      align-items: center;
    }

    .hero__content { max-width: 560px; }

    .hero__badge {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 6px 14px;
      border-radius: 100px;
      background: var(--gold-wash);
      border: 1px solid var(--gold-border);
      font-size: 0.76rem;
      font-weight: 500;
      color: var(--gold);
      margin-bottom: 24px;
    }

    .hero__badge-dot {
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background: var(--gold);
      animation: pulse 2.2s ease-in-out infinite;
    }

    @keyframes pulse {
      0%, 100% { opacity: 1; transform: scale(1); }
      50% { opacity: 0.35; transform: scale(0.8); }
    }

    .hero__title { margin-bottom: 22px; }
    .hero__title em { font-style: italic; color: var(--gold); }

    .hero__desc {
      font-size: 1.06rem;
      line-height: 1.7;
      color: var(--warm-gray);
      margin-bottom: 32px;
      max-width: 490px;
    }

    .hero__actions {
      display: flex;
      align-items: center;
      gap: 14px;
      flex-wrap: wrap;
    }

    .hero__visual { position: relative; }

    .dashboard {
      background: var(--paper);
      border-radius: var(--radius-xl);
      border: 1px solid var(--border-cream);
      box-shadow: 0 24px 80px rgba(18, 18, 18, 0.07), 0 4px 16px rgba(18, 18, 18, 0.04);
      overflow: hidden;
      transform: perspective(1200px) rotateY(-3deg) rotateX(1deg);
      transition: transform 0.6s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .dashboard:hover { transform: perspective(1200px) rotateY(0deg) rotateX(0deg); }

    .dashboard__bar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 12px 18px;
      border-bottom: 1px solid var(--border-cream);
      background: var(--white);
    }

    .dashboard__dots { display: flex; gap: 6px; }
    .dashboard__dots span {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: #e0ddd5;
    }
    .dashboard__dots span:first-child { background: var(--gold-soft); }

    .dashboard__title {
      font-size: 0.7rem;
      font-weight: 600;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: var(--warm-gray-light);
    }

    .dashboard__live {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 0.6rem;
      color: var(--warm-gray-light);
    }
    .dashboard__live::before {
      content: '';
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background: #4a8c5e;
      animation: pulse 1.8s ease-in-out infinite;
    }

    .dashboard__body {
      padding: 18px;
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }

    .d-card {
      background: var(--white);
      border-radius: var(--radius-md);
      border: 1px solid var(--border-cream);
      padding: 14px;
    }
    .d-card--wide { grid-column: 1 / -1; }

    .d-label {
      font-size: 0.6rem;
      font-weight: 600;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: var(--warm-gray-light);
      margin-bottom: 6px;
    }

    .d-value {
      font-family: var(--serif);
      font-size: 1.5rem;
      line-height: 1.1;
      color: var(--ink);
      letter-spacing: -0.02em;
      font-variant-numeric: tabular-nums;
    }
    .d-value--gold { color: var(--gold); }
    .d-sub { font-size: 0.66rem; color: var(--warm-gray-light); margin-top: 4px; }

    .d-trend {
      display: inline-flex;
      align-items: center;
      gap: 3px;
      font-size: 0.62rem;
      font-weight: 600;
      color: #4a8c5e;
      margin-top: 4px;
    }

    .d-chart {
      display: flex;
      align-items: flex-end;
      gap: 4px;
      height: 52px;
      margin-top: 10px;
    }
    .d-chart span {
      flex: 1;
      border-radius: 3px 3px 1px 1px;
      background: var(--paper-2);
    }
    .d-chart span:nth-child(odd) { background: var(--gold-wash); }
    .d-chart span:nth-child(3n) { background: var(--gold-soft); opacity: 0.6; }
    .d-chart span:last-child { background: var(--gold); }

    .d-map {
      height: 96px;
      border-radius: var(--radius-sm);
      background: var(--paper);
      position: relative;
      overflow: hidden;
      margin-top: 8px;
    }
    .d-map::before {
      content: '';
      position: absolute;
      inset: 0;
      background-image:
        linear-gradient(var(--border-cream) 1px, transparent 1px),
        linear-gradient(90deg, var(--border-cream) 1px, transparent 1px);
      background-size: 22px 22px;
      opacity: 0.5;
    }

    .d-pin {
      position: absolute;
      width: 9px;
      height: 9px;
      border-radius: 50%;
      background: var(--gold);
      box-shadow: 0 0 0 4px rgba(160, 115, 2, 0.15);
      animation: pin-pulse 3s ease-in-out infinite;
    }
    .d-pin:nth-child(2) { top: 28%; left: 24%; animation-delay: 0.6s; }
    .d-pin:nth-child(3) { top: 52%; left: 58%; animation-delay: 1.2s; }
    .d-pin:nth-child(4) { top: 34%; left: 76%; animation-delay: 1.8s; }
    .d-pin:nth-child(5) { top: 68%; left: 40%; animation-delay: 2.4s; }

    @keyframes pin-pulse {
      0%, 100% { box-shadow: 0 0 0 4px rgba(160, 115, 2, 0.15); }
      50% { box-shadow: 0 0 0 8px rgba(160, 115, 2, 0.04); }
    }

    .d-list { display: flex; flex-direction: column; gap: 6px; margin-top: 6px; }
    .d-list-item {
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 0.68rem;
      padding: 5px 0;
      border-bottom: 1px solid var(--paper-2);
    }
    .d-list-item:last-child { border-bottom: none; }
    .d-list-item span:first-child { color: var(--warm-gray); display: flex; align-items: center; gap: 6px; }
    .d-list-item span:last-child { font-weight: 600; color: var(--ink); }
    .d-list-item.is-new { animation: feed-in 0.5s cubic-bezier(0.22, 1, 0.36, 1); }
    @keyframes feed-in {
      from { opacity: 0; transform: translateY(-8px); }
      to { opacity: 1; transform: none; }
    }
    .d-status { width: 5px; height: 5px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
    .d-status--green { background: #4a8c5e; }
    .d-status--gold { background: var(--gold); }

    /* ============================================
       PLANS / PRICING (VIEWPORT-FITTED + 68PX OFFSET)
       ============================================ */
    #plans {
      scroll-margin-top: 68px;
      padding: 40px 0 48px;
    }

    .plans-bar {
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      background-color: var(--near-black);
      height: 5px;
      width: 100%;
    }

    .plans-intro {
      text-align: center;
      max-width: 620px;
      margin: 0 auto 26px;
    }

    .plans-intro .overline {
      background-color: var(--gold);
      color: var(--white);
      padding: 5px 14px;
      border-radius: 100px;
      line-height: 1;
      letter-spacing: 0.18em;
      margin-bottom: 12px;
    }

    .plans-intro .heading-lg {
      font-size: clamp(1.75rem, 3vw, 2.35rem);
      margin-bottom: 10px;
    }

    .plans-intro .body-lg {
      font-size: 0.95rem;
      line-height: 1.55;
    }

    .billing-toggle {
      display: inline-flex;
      background: var(--paper);
      border: 1px solid var(--border-cream);
      border-radius: 100px;
      padding: 4px;
      gap: 4px;
      margin-top: 16px;
    }

    .billing-toggle__btn {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 8px 18px;
      border-radius: 100px;
      font-size: 0.82rem;
      font-weight: 500;
      color: var(--warm-gray);
      transition: all 0.25s cubic-bezier(0.22, 1, 0.36, 1);
    }

    .billing-toggle__btn.is-active {
      background: var(--white);
      color: var(--ink);
      box-shadow: 0 1px 4px rgba(18, 18, 18, 0.08), 0 0 0 1px var(--border-cream);
    }

    .billing-toggle__save {
      font-size: 0.64rem;
      font-weight: 600;
      color: var(--gold);
      background: var(--gold-wash);
      border: 1px solid var(--gold-border);
      padding: 2px 7px;
      border-radius: 100px;
    }

    .plans {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 20px;
      align-items: stretch;
    }

    .plan {
      background: var(--white);
      border: 1px solid var(--border-cream);
      border-radius: var(--radius-lg);
      padding: 24px 24px;
      transition: border-color 0.3s ease, transform 0.3s ease, box-shadow 0.3s ease;
      position: relative;
      display: flex;
      flex-direction: column;
    }
    .plan:hover {
      border-color: var(--gold-border);
      transform: translateY(-4px);
      box-shadow: var(--shadow-whisper);
    }

    .plan--featured {
      background: var(--near-black);
      border-color: var(--gold);
      color: var(--paper);
    }
    .plan--featured:hover { border-color: var(--gold-soft); }

    .plan__tag {
      position: absolute;
      top: -11px;
      left: 50%;
      transform: translateX(-50%);
      background: var(--gold);
      color: var(--white);
      font-size: 0.64rem;
      font-weight: 600;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      padding: 4px 13px;
      border-radius: 100px;
      white-space: nowrap;
    }

    .plan__name {
      font-family: var(--serif);
      font-size: 1.25rem;
      margin-bottom: 6px;
    }
    .plan--featured .plan__name { color: var(--paper); }

    .plan__desc {
      font-size: 0.82rem;
      color: var(--warm-gray);
      line-height: 1.5;
      margin-bottom: 16px;
      min-height: 38px;
    }
    .plan--featured .plan__desc { color: var(--warm-gray-light); }

    .plan__price {
      display: flex;
      align-items: baseline;
      gap: 6px;
      margin-bottom: 4px;
    }

    .plan__amount {
      font-family: var(--serif);
      font-size: 2.15rem;
      line-height: 1;
      letter-spacing: -0.03em;
      font-variant-numeric: tabular-nums;
      display: inline-block;
    }
    .plan--featured .plan__amount { color: var(--gold-soft); }

    .plan__amount.is-changing { animation: price-pop 0.35s cubic-bezier(0.22, 1, 0.36, 1); }
    @keyframes price-pop {
      0% { opacity: 0; transform: translateY(7px); }
      100% { opacity: 1; transform: none; }
    }

    .plan__period { font-size: 0.8rem; color: var(--warm-gray-light); }
    .plan__billed { font-size: 0.72rem; color: var(--warm-gray-light); margin-bottom: 18px; }

    .plan__features {
      list-style: none;
      display: flex;
      flex-direction: column;
      gap: 9px;
      margin-bottom: 22px;
      font-size: 0.81rem;
      flex: 1;
    }

    .plan__features li {
      display: flex;
      align-items: flex-start;
      gap: 10px;
      font-size: 0.81rem;
      line-height: 1.45;
      color: var(--warm-gray);
    }
    .plan--featured .plan__features li { color: var(--warm-gray-light); }

    .plan__check {
      flex-shrink: 0;
      width: 16px;
      height: 16px;
      border-radius: 50%;
      background: var(--gold-wash);
      border: 1px solid var(--gold-border);
      display: flex;
      align-items: center;
      justify-content: center;
      margin-top: 1px;
    }
    .plan__check svg {
      width: 9px;
      height: 9px;
      stroke: var(--gold);
      fill: none;
      stroke-width: 2.5;
      stroke-linecap: round;
      stroke-linejoin: round;
    }
    .plan--featured .plan__check { background: rgba(160, 115, 2, 0.2); border-color: var(--gold); }
    .plan--featured .plan__check svg { stroke: var(--gold-soft); }

    .plan__cta { width: 100%; margin-top: auto; }

    .footer-bar {
      background-color: var(--near-black);
      color: var(--warm-gray-light);
      text-align: center;
      padding: 10px 20px;
      font-size: 0.72rem;
      letter-spacing: 0.02em;
      border-top: 1px solid var(--border-dark);
    }

    .reveal {
      opacity: 0;
      transform: translateY(20px);
      transition: opacity 0.8s cubic-bezier(0.22, 1, 0.36, 1),
                  transform 0.8s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .reveal.is-visible { opacity: 1; transform: translateY(0); }
    .reveal-delay-1 { transition-delay: 0.08s; }
    .reveal-delay-2 { transition-delay: 0.16s; }

    @media (max-width: 1024px) {
      .hero__grid { grid-template-columns: 1fr; gap: 44px; }
      .hero__content { max-width: 100%; }
      .hero__desc { max-width: 100%; }
      .hero__visual { max-width: 560px; margin: 0 auto; width: 100%; }
    }

    @media (max-width: 768px) {
      .nav__actions .btn--ghost { display: none; }
      .nav__toggle { display: flex; }

      .nav--open .nav__links {
        display: flex;
        position: absolute;
        top: 68px;
        left: 0;
        right: 0;
        flex-direction: column;
        align-items: flex-start;
        gap: 16px;
        padding: 20px 24px;
        background: var(--white);
        border-bottom: 1px solid var(--border-cream);
        box-shadow: 0 16px 32px rgba(18, 18, 18, 0.06);
      }

      .hero { padding: 112px 0 60px; }
      .hero__actions { flex-direction: column; align-items: stretch; }
      .hero__actions .btn { width: 100%; }

      .plans { grid-template-columns: 1fr; max-width: 440px; margin: 0 auto; }
      .plan--featured { order: -1; }
    }

    @media (max-width: 480px) {
      .container { padding: 0 20px; }
      .hero__badge { font-size: 0.7rem; }
      .dashboard__body { grid-template-columns: 1fr; }
      .billing-toggle { width: 100%; justify-content: center; }
    }

    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after {
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
        transition-duration: 0.01ms !important;
      }
      .reveal { opacity: 1; transform: none; }
    }
  </style>
</head>
<body>

  <nav class="nav" aria-label="Main navigation">
    <div class="container nav__inner">
      <a href="<?= BASE_URL ?>/" class="nav__brand">
        <span class="nav__mark">BK</span>
        BANAM KHATA
      </a>
      <ul class="nav__links">
        <?php if ($isLoggedIn): ?>
          <li><a href="<?= BASE_URL ?>/modules/dashboard/index.php">Go to Dashboard</a></li>
        <?php else: ?>
          <li><a href="<?= BASE_URL ?>/auth/login.php">Sign in</a></li>
          <li><a href="<?= BASE_URL ?>/auth/onboarding.php?plan=tier1">Create account</a></li>
        <?php endif; ?>
        <li><a href="#plans">Explore plans</a></li>
      </ul>
      <div class="nav__actions">
        <?php if ($isLoggedIn): ?>
          <a href="<?= BASE_URL ?>/modules/dashboard/index.php" class="btn btn--ghost btn--sm">Go to Dashboard</a>
        <?php else: ?>
          <a href="<?= BASE_URL ?>/auth/login.php" class="btn btn--ghost btn--sm">Sign in</a>
        <?php endif; ?>
        <a href="#plans" class="btn btn--primary btn--sm">Explore plans</a>
      </div>
      <button class="nav__toggle" type="button" aria-label="Toggle menu" aria-expanded="false">
        <span></span><span></span><span></span>
      </button>
    </div>
  </nav>

  <header class="hero">
    <div class="container">
      <div class="hero__grid">
        <div class="hero__content reveal">
          <div class="hero__badge">
            <span class="hero__badge-dot"></span>
            Distribution &amp; Accounting, in one place
          </div>
          <h1 class="display hero__title">
            Move goods.<br />
            <em>Know everything.</em>
          </h1>
          <p class="hero__desc">
            BANAM KHATA is the distribution and accounting ERP that connects your
            warehouses, delivery routes, and ledgers into a single, live view.
            Stop reconciling spreadsheets. Start moving with confidence.
          </p>
          <div class="hero__actions">
            <a href="#plans" class="btn btn--gold btn--lg">Explore plans</a>
            <a href="<?= BASE_URL ?>/auth/onboarding.php?plan=tier1" class="btn btn--ghost btn--lg">
              Start free trial
            </a>
          </div>
        </div>

        <div class="hero__visual reveal reveal-delay-2">
          <div class="dashboard" role="img" aria-label="BANAM KHATA dashboard preview">
            <div class="dashboard__bar">
              <div class="dashboard__dots">
                <span></span><span></span><span></span>
              </div>
              <span class="dashboard__title">BANAM KHATA — Operations</span>
              <span class="dashboard__live">Live</span>
            </div>
            <div class="dashboard__body">
              <div class="d-card">
                <div class="d-label">Orders today</div>
                <div class="d-value" data-count-to="1284">1,284</div>
                <div class="d-trend">
                  <svg width="10" height="10" viewBox="0 0 10 10" fill="none" stroke="#4a8c5e" stroke-width="1.5" stroke-linecap="round"><path d="M2 7L5 3L8 7"/></svg>
                  12.4%
                </div>
              </div>
              <div class="d-card">
                <div class="d-label">On-time delivery</div>
                <div class="d-value d-value--gold" data-count-to="98.2" data-decimals="1" data-suffix="%">98.2%</div>
                <div class="d-sub">Across 14 routes</div>
              </div>
              <div class="d-card d-card--wide">
                <div class="d-label">Order volume — last 7 days</div>
                <div class="d-chart">
                  <span style="height:38%"></span>
                  <span style="height:62%"></span>
                  <span style="height:48%"></span>
                  <span style="height:84%"></span>
                  <span style="height:70%"></span>
                  <span style="height:92%"></span>
                  <span style="height:78%"></span>
                </div>
              </div>
              <div class="d-card">
                <div class="d-label">Active routes</div>
                <div class="d-map">
                  <div class="d-pin"></div>
                  <div class="d-pin"></div>
                  <div class="d-pin"></div>
                  <div class="d-pin"></div>
                  <div class="d-pin"></div>
                </div>
              </div>
              <div class="d-card">
                <div class="d-label">Recent activity</div>
                <div class="d-list" aria-live="polite">
                  <div class="d-list-item">
                    <span><span class="d-status d-status--green"></span> PO #4821 received</span>
                    <span>2m</span>
                  </div>
                  <div class="d-list-item">
                    <span><span class="d-status d-status--gold"></span> Manifest #14 dispatched</span>
                    <span>8m</span>
                  </div>
                  <div class="d-list-item">
                    <span><span class="d-status d-status--green"></span> Invoice #1192 settled</span>
                    <span>14m</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </header>

  <section class="section section--white" id="plans">
    <div class="plans-bar" aria-hidden="true"></div>

    <div class="container">
      <div class="plans-intro reveal">
        <span class="overline">Plans</span>
        <h2 class="heading-lg">Start where you are.<br />Scale when you're ready.</h2>
        <p class="body-lg">
          Every plan runs on the complete BANAM KHATA ledger engine. Choose the
          operational tier that fits your distribution network today.
        </p>
        <div class="billing-toggle" role="group" aria-label="Billing period">
          <button type="button" class="billing-toggle__btn is-active" data-period="monthly" aria-pressed="true">
            Monthly
          </button>
          <button type="button" class="billing-toggle__btn" data-period="annual" aria-pressed="false">
            Annual <span class="billing-toggle__save">−20%</span>
          </button>
        </div>
      </div>

      <div class="plans">
        <!-- Plan 1: Tier 1 -->
        <div class="plan reveal" data-plan="tier1">
          <h3 class="plan__name">Tier 1</h3>
          <p class="plan__desc">
            For single-warehouse operations getting off spreadsheets.
          </p>
          <div class="plan__price">
            <span class="plan__amount" data-price-monthly="$149" data-price-annual="$119">$149</span>
            <span class="plan__period">/ month</span>
          </div>
          <p class="plan__billed" data-billed>Billed monthly · 14-day free trial</p>
          <ul class="plan__features">
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Single-warehouse real-time stock tracking &amp; adjustments
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Direct POS / cash &amp; credit invoicing + sales returns
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Quick supplier billing &amp; stock replenishment
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Customer &amp; Supplier Ledgers with live running balances
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Cash Book, Banks &amp; Wallets, Expense Management &amp; Trial Balance
            </li>
          </ul>
          <a href="<?= BASE_URL ?>/auth/onboarding.php?plan=tier1" class="btn btn--primary plan__cta">
            Start free trial
          </a>
        </div>

        <!-- Plan 2: Tier 2 (Featured) -->
        <div class="plan plan--featured reveal reveal-delay-1" data-plan="tier2">
          <span class="plan__tag">Most popular</span>
          <h3 class="plan__name">Tier 2</h3>
          <p class="plan__desc">
            For multi-warehouse distributors scaling sales &amp; procurement.
          </p>
          <div class="plan__price">
            <span class="plan__amount" data-price-monthly="$399" data-price-annual="$319">$399</span>
            <span class="plan__period">/ month</span>
          </div>
          <p class="plan__billed" data-billed>Billed monthly · 14-day free trial</p>
          <ul class="plan__features">
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Multi-warehouse inventory &amp; inter-warehouse stock transfers
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Multi-UoM (Base/Pack), custom price lists &amp; BOGO schemes
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Quotations, Sales Orders &amp; partial Purchase Order receiving
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              GST / WHT tax profiles, credit limits &amp; Cash/Bank Vouchers
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Multi-staff accounts, custom role permissions (RBAC) &amp; territory tagging
            </li>
          </ul>
          <a href="<?= BASE_URL ?>/auth/onboarding.php?plan=tier2" class="btn btn--gold plan__cta">
            Start free trial
          </a>
        </div>

        <!-- Plan 3: Custom -->
        <div class="plan reveal reveal-delay-2" data-plan="tier3">
          <h3 class="plan__name">Custom</h3>
          <p class="plan__desc">
            Full distribution ERP with van sales, fleet &amp; complete accounting.
          </p>
          <div class="plan__price">
            <span class="plan__amount">Custom</span>
          </div>
          <p class="plan__billed">Tailored to your distribution network</p>
          <ul class="plan__features">
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Everything in Tier 2 + unlimited operational scale
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Van Sales, Delivery Manifests &amp; live POD capture
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Driver &amp; vehicle assignment + Cash-in-Transit reconciliation
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Order Booker territory lock &amp; dedicated booker dashboard
            </li>
            <li>
              <span class="plan__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
              Balance Sheet, Cash Flow, Party Aging &amp; Credit/Debit Notes
            </li>
          </ul>
          <a href="<?= BASE_URL ?>/auth/onboarding.php?plan=tier3" class="btn btn--ghost plan__cta">
            Start free trial
          </a>
        </div>
      </div>
    </div>
  </section>

  <footer class="footer-bar">
    &copy; 2026 BANAM KHATA. All rights reserved.
  </footer>

  <script>
    (function () {
      'use strict';

      const nav = document.querySelector('.nav');
      const onScroll = () => nav.classList.toggle('is-scrolled', window.scrollY > 8);
      window.addEventListener('scroll', onScroll, { passive: true });
      onScroll();

      const navToggle = document.querySelector('.nav__toggle');
      const navLinks = document.querySelector('.nav__links');

      navToggle.addEventListener('click', () => {
        const open = nav.classList.toggle('nav--open');
        navToggle.setAttribute('aria-expanded', String(open));
      });

      navLinks.querySelectorAll('a').forEach((a) =>
        a.addEventListener('click', () => {
          nav.classList.remove('nav--open');
          navToggle.setAttribute('aria-expanded', 'false');
        })
      );

      const reveals = document.querySelectorAll('.reveal');
      const io = new IntersectionObserver(
        (entries) => {
          entries.forEach((entry) => {
            if (entry.isIntersecting) {
              entry.target.classList.add('is-visible');
              io.unobserve(entry.target);
            }
          });
        },
        { threshold: 0.12, rootMargin: '0px 0px -40px 0px' }
      );
      reveals.forEach((el) => io.observe(el));

      function animateCounter(el) {
        const target = parseFloat(el.dataset.countTo);
        const decimals = parseInt(el.dataset.decimals || '0', 10);
        const suffix = el.dataset.suffix || '';
        const duration = 1600;
        const start = performance.now();

        function tick(now) {
          const p = Math.min((now - start) / duration, 1);
          const eased = 1 - Math.pow(1 - p, 3);
          const value = target * eased;
          el.textContent =
            value.toLocaleString('en-US', {
              minimumFractionDigits: decimals,
              maximumFractionDigits: decimals
            }) + suffix;
          if (p < 1) requestAnimationFrame(tick);
        }
        requestAnimationFrame(tick);
      }

      document.querySelectorAll('[data-count-to]').forEach((el, i) => {
        setTimeout(() => animateCounter(el), 400 + i * 160);
      });

      const feed = document.querySelector('.d-list');
      const feedPool = [
        ['green', 'PO #4821 received'],
        ['gold', 'Manifest #14 dispatched'],
        ['green', 'Invoice #1192 settled'],
        ['gold', 'Stock transfer — Main WH']
      ];
      let feedIndex = 0;

      setInterval(() => {
        const [status, label] = feedPool[feedIndex % feedPool.length];
        feedIndex++;

        const item = document.createElement('div');
        item.className = 'd-list-item is-new';
        item.innerHTML =
          '<span><span class="d-status d-status--' + status + '"></span> ' +
          label +
          '</span><span>now</span>';

        feed.prepend(item);
        while (feed.children.length > 3) {
          feed.lastElementChild.remove();
        }
      }, 4200);

      const billingBtns = document.querySelectorAll('.billing-toggle__btn');
      const priceEls = document.querySelectorAll('[data-price-monthly]');
      const billedEls = document.querySelectorAll('[data-billed]');

      function setBilling(period) {
        billingBtns.forEach((btn) => {
          const active = btn.dataset.period === period;
          btn.classList.toggle('is-active', active);
          btn.setAttribute('aria-pressed', String(active));
        });

        priceEls.forEach((el) => {
          el.textContent =
            period === 'annual' ? el.dataset.priceAnnual : el.dataset.priceMonthly;
          el.classList.remove('is-changing');
          void el.offsetWidth;
          el.classList.add('is-changing');
        });

        billedEls.forEach((el) => {
          el.textContent =
            period === 'annual'
              ? 'Billed annually · 14-day free trial'
              : 'Billed monthly · 14-day free trial';
        });
      }

      billingBtns.forEach((btn) =>
        btn.addEventListener('click', () => setBilling(btn.dataset.period))
      );

      window.addEventListener('resize', () => {
        if (window.innerWidth > 768) {
          nav.classList.remove('nav--open');
          navToggle.setAttribute('aria-expanded', 'false');
        }
      });
    })();
  </script>
</body>
</html>
