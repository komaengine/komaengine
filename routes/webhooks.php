<?php

/*
 * Webhook routes enabled plugins declared while booting: /webhooks/<slug>/...,
 * named webhook.<slug>.<name>. bootstrap/app.php loads this file after the web
 * and api routes and outside both groups, so these routes carry no session
 * and no CSRF check. Each plugin verifies its own requests' signatures.
 */

app(App\Engine\Plugins\PluginRoutes::class)->registerWebhookRoutes();
