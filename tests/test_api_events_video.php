<?php
// Tests events/video/<id> (api/src/Controller/EventsController.php), which renders an
// event to a video file with zmvideo.pl, as the event view's Video page does, through the
// whole API in this process, with a stand-in zmvideo.pl that records its arguments
// (ZoneMinder master's API since 9459d91fa0).
//
// What must hold, for a user denied monitor 2, events 10 (monitor 1) and 20 (monitor 2):
//   - POST only (405), an unknown event 404, an event on a monitor the user may not view
//     401, no Events permission 401: zmvideo.pl not run
//   - videoFormat one of ZM_FFMPEG_FORMATS (without its * marker), rate a whole number in
//     zmvideo.pl's range (25..10000, /100), scale one too (25..400) or WxH up to 7680,
//     transform none or hue=s=0 (the Video page's choices): else 400, not run
//   - each value reaches zmvideo.pl as one argument; overwrite adds -o
//   - {"video": <the file zmvideo.pl printed>}; a failed run is a 500 (its message hidden, as every 500's)
//
// The stand-in is a shell script, so the scratch copy must be on a file system that allows
// exec (TMPDIR=<dir> tests/run.sh where /tmp is noexec).
//
// Run: tests/run.sh test_api_events_video.php

define('ZM_PATH_BIN', __DIR__.'/events-video-bin');
define('ZM_OPT_FFMPEG', true);
define('ZM_FFMPEG_FORMATS', 'mpg mpeg wmv asf avi* mov swf 3gp** mp4');
require_once __DIR__.'/support/api.php';

@mkdir(ZM_PATH_BIN);
$argsFile = ZM_PATH_BIN.'/args';
$rcFile = ZM_PATH_BIN.'/rc';
// Writes one argument per line to the args file, prints a file name, exits with rc.
file_put_contents(ZM_PATH_BIN.'/zmvideo.pl', "#!/bin/sh\n"
  .": > ".escapeshellarg($argsFile)."\n"
  ."for a in \"\$@\"; do printf '%s\\n' \"\$a\" >> ".escapeshellarg($argsFile)."; done\n"
  ."echo 'Generating video'\n"
  ."echo '/var/cache/zoneminder/events/1/2026-01-01/10/Event-10-r1-s1.avi'\n"
  ."exit \$(cat ".escapeshellarg($rcFile)." 2>/dev/null || echo 0)\n");
chmod(ZM_PATH_BIN.'/zmvideo.pl', 0755);

$users = array(
  'scoped' => userRow('scoped', array('Events' => 'View', 'Monitors' => 'View')),
  'viewer' => userRow('viewer', array('Events' => 'View', 'Monitors' => 'View')),
  'monitors' => userRow('monitors', array('Monitors' => 'View')),
);
$events = array(10 => 1, 20 => 2);
$db = new FakeDb();
$db->on('/FROM Users WHERE Enabled=1 AND Username=\?/', function ($sql, $p) use ($users) {
    return isset($users[$p[0]]) ? array($users[$p[0]]) : array();
  })
  ->on('/FROM `Monitors_Permissions` WHERE/', function ($sql, $p) use ($users) {
    return ($p == array($users['scoped']['Id'])) ? array(array('Id' => 1, 'MonitorId' => 2, 'UserId' => $p[0], 'Permission' => 'None')) : array();
  })
  ->on('/FROM `Groups_Permissions`/', array())
  ->on('/Sessions/', array())
  ->on('/^SELECT \* FROM `Events` WHERE `Id`\s*=\s*\?/', function ($sql, $p) use ($events) {
    return isset($events[$p[0]]) ? array(array('Id' => $p[0], 'MonitorId' => $events[$p[0]], 'Name' => "Event {$p[0]}", 'StorageId' => 0)) : array();
  })
  ->on('/FROM `Monitors` WHERE `Id`\s*=\s*\?/', function ($sql, $p) {
    return array(array('Id' => $p[0], 'Name' => "m{$p[0]}", 'Deleted' => 0, 'ServerId' => null));
  })
  ->on('/./', array());
apiBoot($db);

/** status, body (or the error message), and zmvideo.pl's arguments or null when it didn't run */
function video($id, $user, array $form, $method = 'POST', $rc = 0) {
  global $argsFile, $rcFile;
  @unlink($argsFile);
  file_put_contents($rcFile, (string)$rc);
  $a = answered(api($method, "events/video/$id.json", $user, $form));
  return array($a[0], isset($a[1]['data']['message']) ? $a[1]['data']['message'] : $a[1],
    is_file($argsFile) ? file($argsFile, FILE_IGNORE_NEW_LINES) : null);
}
$good = array('videoFormat' => 'avi', 'rate' => '100', 'scale' => '100');

echo "generate\n";
check('the file zmvideo.pl printed; event, format, rate and scale as arguments', video(10, 'viewer', $good),
  array(200, array('video' => '/var/cache/zoneminder/events/1/2026-01-01/10/Event-10-r1-s1.avi'),
    array('-e', '10', '-f', 'avi', '-r', '1.00', '-s', '1.00')));
check('WxH, a transform, overwrite', video(10, 'viewer', array('videoFormat' => 'mp4', 'rate' => '200', 'scale' => '640x480',
    'transform' => 'hue=s=0', 'overwrite' => '1'))[2],
  array('-e', '10', '-f', 'mp4', '-r', '2.00', '-S', '640x480', '-t', 'hue=s=0', '-o'));
check('a format with two markers (3gp**)', video(10, 'viewer', array('videoFormat' => '3gp') + $good)[0], 200);
check('zmvideo.pl fails: 500', array_slice(video(10, 'viewer', $good, 'POST', 1), 0, 2), array(500, 'An Internal Error Has Occurred.'));

echo "refused\n";
check('GET: 405, not run', video(10, 'viewer', $good, 'GET'), array(405, 'Method Not Allowed', null));
check('an unknown event: 404, not run', video(99, 'viewer', $good), array(404, 'Invalid event', null));
check('a monitor the user may not view: 401, not run', video(20, 'scoped', $good), array(401, 'Insufficient Privileges', null));
check('no Events permission: 401, not run', array(video(10, 'monitors', $good)[0], video(10, 'monitors', $good)[2]), array(401, null));
$message = 'videoFormat must be one of: mpg, mpeg, wmv, asf, avi, mov, swf, 3gp, mp4';
foreach (array(
  'no videoFormat' => array(array('videoFormat' => null), $message),
  'videoFormat mkv' => array(array('videoFormat' => 'mkv'), $message),
  'videoFormat avi*' => array(array('videoFormat' => 'avi*'), $message),
  'videoFormat a list' => array(array('videoFormat' => array('avi')), $message),
  'videoFormat with a shell character' => array(array('videoFormat' => 'avi;id'), $message),
  'no rate' => array(array('rate' => null), 'rate must be a whole number from 25 to 10000'),
  'rate 0' => array(array('rate' => '0'), 'rate must be a whole number from 25 to 10000'),
  'rate 1.5' => array(array('rate' => '1.5'), 'rate must be a whole number from 25 to 10000'),
  'rate 20000' => array(array('rate' => '20000'), 'rate must be a whole number from 25 to 10000'),
  'rate -100' => array(array('rate' => '-100'), 'rate must be a whole number from 25 to 10000'),
  'no scale' => array(array('scale' => null), 'scale must be a whole number from 25 to 400, or WxH'),
  'scale 1000' => array(array('scale' => '1000'), 'scale must be a whole number from 25 to 400, or WxH'),
  'scale 99999x99999' => array(array('scale' => '99999x99999'), 'scale must be a whole number from 25 to 400, or WxH'),
  'scale 0x480' => array(array('scale' => '0x480'), 'scale must be a whole number from 25 to 400, or WxH'),
  'scale 640x480 -o' => array(array('scale' => '640x480 -o'), 'scale must be a whole number from 25 to 400, or WxH'),
  'transform movie=x' => array(array('transform' => 'movie=x'), 'Invalid transform'),
  'transform a list' => array(array('transform' => array('hue=s=0')), 'Invalid transform'),
) as $label => list($change, $error)) {
  $form = $good;
  foreach ($change as $k => $v) {
    if ($v === null) unset($form[$k]); else $form[$k] = $v;
  }
  check("$label: 400, not run", video(10, 'viewer', $form), array(400, $error, null));
}

done();
