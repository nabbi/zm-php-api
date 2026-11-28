<?php
// A stand-in zmdc.pl (and zmu) for tests that check which daemon commands the
// API runs. Define ZM_PATH_BIN as a directory under the test's scratch copy
// before requiring support/api.php, then call zmdcStub().
//
//   zmdcCalls()          the zmdc.pl calls since the last zmdcReset(), one
//                        string of arguments each ("start zmc -m 1")
//   zmdcReply($out, $rc) what every later call prints and its exit status
//
// The scripts are shell, so the scratch copy must be on a file system that
// allows exec (TMPDIR=<dir> tests/run.sh where /tmp is noexec).

function zmdcStub() {
  @mkdir(ZM_PATH_BIN);
  foreach (array('zmdc.pl', 'zmu') as $name) {
    file_put_contents(ZM_PATH_BIN.'/'.$name, "#!/bin/sh\n"
      ."echo \"$name \$*\" >> ".escapeshellarg(ZM_PATH_BIN.'/calls')."\n"
      ."[ -f ".escapeshellarg(ZM_PATH_BIN.'/reply')." ] && cat ".escapeshellarg(ZM_PATH_BIN.'/reply')."\n"
      ."exit \$(cat ".escapeshellarg(ZM_PATH_BIN.'/rc')." 2>/dev/null || echo 0)\n");
    chmod(ZM_PATH_BIN.'/'.$name, 0755);
  }
  zmdcReply('', 0);
  zmdcReset();
}

function zmdcReply($output, $rc = 0) {
  if ($output === '') @unlink(ZM_PATH_BIN.'/reply');
  else file_put_contents(ZM_PATH_BIN.'/reply', $output."\n");
  file_put_contents(ZM_PATH_BIN.'/rc', (string)$rc);
}

function zmdcReset() {
  @unlink(ZM_PATH_BIN.'/calls');
  // ZoneMinder's daemonStatus() asks zmdc.pl once per request and keeps the answer.
  unset($GLOBALS['daemon_status'], $GLOBALS['daemon_running']);
}

/** The zmdc.pl calls since zmdcReset(), without the program name; zmu calls with it ("zmu ..."). */
function zmdcCalls() {
  $lines = is_file(ZM_PATH_BIN.'/calls') ? file(ZM_PATH_BIN.'/calls', FILE_IGNORE_NEW_LINES) : array();
  return array_map(function ($l) { return strpos($l, 'zmdc.pl ') === 0 ? substr($l, 8) : $l; }, $lines);
}
