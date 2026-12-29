<?php
/**
 * Unit tests for Metrics/after/Metrics_webhook handler.
 *
 * Run with: php metrics-webhook-test.php
 *
 * This tests the handler logic without requiring the full Qbix stack.
 * It mocks the DB classes and verifies the handler processes events correctly.
 */

$passed = 0;
$failed = 0;

function assert_test($name, $ok) {
    global $passed, $failed;
    if ($ok) {
        echo "  ✓ $name\n";
        $passed++;
    } else {
        echo "  ✗ $name\n";
        $failed++;
    }
}

// ── Mock classes ──

class Db {
    static function now() { return date('Y-m-d H:i:s'); }
}

class Metrics_Visit {
    public $id = 'visit-test';
    public $lastActionId = 'action-test';
    public $lastTime;
    private static $instance;

    static function current($trackerId = null) {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    function save($upsert = false) {
        // Track that save was called
        $GLOBALS['_visit_saved'] = true;
        return true;
    }
}

class Metrics_Conversion {
    public $visitId;
    public $name;
    public $trackerId;
    private static $saved = array();

    function save($upsert = false) {
        self::$saved[] = array(
            'visitId' => $this->visitId,
            'name' => $this->name,
            'trackerId' => $this->trackerId,
        );
        return true;
    }

    static function getSaved() { return self::$saved; }
    static function reset() { self::$saved = array(); }
}

class Metrics_Tracker {
    public $id;
    public $publisherId;
    private $retrieved = false;

    function retrieve() { return $this->retrieved; }

    function save($upsert = false) {
        $GLOBALS['_tracker_saved'] = $this->id;
        return true;
    }
}

class Metrics_Trait {
    public $id;
    public $name;
    public $content;

    function retrieve() { return false; }
    function save($upsert = false) {
        $GLOBALS['_trait_saved'][] = $this->id;
        return true;
    }
}

class Metrics_TrackerTrait {
    public $trackerId;
    public $traitId;

    function save($upsert = false) {
        $GLOBALS['_tt_saved'][] = array($this->trackerId, $this->traitId);
        return true;
    }
}

// Load the handler
require_once __DIR__ . '/../handlers/Metrics/after/Metrics_webhook.php';

echo "\n═══ Metrics Webhook Handler Tests ═══\n\n";

// Test 1: Goal conversion
echo "  Goal conversions:\n";
Metrics_Conversion::reset();
Metrics_after_Metrics_webhook(array(
    'event' => 'goal:signup',
    'base' => 'goal',
    'trackerId' => 'campaign/launch',
    'visitorId' => 'v1',
    'path' => '/signup',
    'dataArr' => array(),
));
$saved = Metrics_Conversion::getSaved();
assert_test('Goal creates Metrics_Conversion row', count($saved) === 1);
assert_test('Goal name is "signup"', $saved[0]['name'] === 'signup');
assert_test('Goal trackerId preserved', $saved[0]['trackerId'] === 'campaign/launch');

// Test 2: Engagement event updates visit lastTime
echo "\n  Engagement events:\n";
$GLOBALS['_visit_saved'] = false;
Metrics_after_Metrics_webhook(array(
    'event' => 'media-checkpoint:video1',
    'base' => 'media-checkpoint',
    'trackerId' => '',
    'visitorId' => 'v2',
    'path' => '/watch',
    'dataArr' => array('position' => 30, 'duration' => 120),
));
assert_test('Media checkpoint touches visit lastTime', $GLOBALS['_visit_saved'] === true);

$GLOBALS['_visit_saved'] = false;
Metrics_after_Metrics_webhook(array(
    'event' => 'depth:50%',
    'base' => 'depth',
    'trackerId' => '',
    'visitorId' => 'v3',
    'path' => '/article',
    'dataArr' => array(),
));
assert_test('Scroll depth touches visit lastTime', $GLOBALS['_visit_saved'] === true);

$GLOBALS['_visit_saved'] = false;
Metrics_after_Metrics_webhook(array(
    'event' => 'click',
    'base' => 'click',
    'trackerId' => '',
    'visitorId' => 'v4',
    'path' => '/page',
    'dataArr' => array(),
));
assert_test('Click event touches visit lastTime', $GLOBALS['_visit_saved'] === true);

// Test 3: Non-engagement event does NOT touch visit
$GLOBALS['_visit_saved'] = false;
Metrics_after_Metrics_webhook(array(
    'event' => 'loaded',
    'base' => 'loaded',
    'trackerId' => '',
    'visitorId' => 'v5',
    'path' => '/home',
    'dataArr' => array(),
));
assert_test('Loaded event does NOT touch visit lastTime', $GLOBALS['_visit_saved'] === false);

// Test 4: Tracker trait enrichment
echo "\n  Tracker traits:\n";
$GLOBALS['_tracker_saved'] = null;
$GLOBALS['_trait_saved'] = array();
$GLOBALS['_tt_saved'] = array();
Metrics_after_Metrics_webhook(array(
    'event' => 'loaded',
    'base' => 'loaded',
    'trackerId' => 'pub123/newsletter',
    'visitorId' => 'v6',
    'path' => '/landing',
    'dataArr' => array(),
));
assert_test('Tracker row created for pub123/newsletter', $GLOBALS['_tracker_saved'] === 'pub123/newsletter');
assert_test('Medium trait "email" attached for slash-delimited tracker',
    in_array('medium_email', $GLOBALS['_trait_saved']));

// Test 5: Server-side hit adds content_type trait
$GLOBALS['_trait_saved'] = array();
$GLOBALS['_tt_saved'] = array();
Metrics_after_Metrics_webhook(array(
    'event' => 'loaded',
    'base' => 'loaded',
    'trackerId' => 'campaign1',
    'visitorId' => 'v7',
    'path' => '/doc.pdf',
    'dataArr' => array('server' => true, 'type' => 'application/pdf'),
));
assert_test('Server-side hit attaches content_type trait',
    in_array('type_application_pdf', $GLOBALS['_trait_saved']));

// Test 6: Empty event is ignored
$GLOBALS['_visit_saved'] = false;
Metrics_Conversion::reset();
Metrics_after_Metrics_webhook(array(
    'event' => '',
    'base' => '',
    'trackerId' => '',
    'visitorId' => '',
    'path' => '',
    'dataArr' => array(),
));
assert_test('Empty event is ignored', !$GLOBALS['_visit_saved'] && count(Metrics_Conversion::getSaved()) === 0);

// Summary
echo "\n╔══════════════════════════════════════════╗\n";
if ($failed === 0) {
    echo "║  ✓ ALL WEBHOOK TESTS PASSED              ║\n";
} else {
    echo "║  ✗ SOME WEBHOOK TESTS FAILED             ║\n";
}
echo "╚══════════════════════════════════════════╝\n";
echo "  Passed: $passed\n";
echo "  Failed: $failed\n";
exit($failed);
