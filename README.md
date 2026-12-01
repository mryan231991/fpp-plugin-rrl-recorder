# Rocky Ridge Lights Request Recorder (FPP plugin)

Counts Remote Falcon song requests while Viewer Control is on and saves them to `stats.json` in the
[rockyridgelights](https://github.com/mryan231991/rockyridgelights) repo. The viewer page reads that file for
its "Hot tonight" and "Fan favorites" badges.

## Install

1. In FPP: **Content Setup → Plugin Manager**. Paste `https://github.com/mryan231991/fpp-plugin-rrl-recorder`
   into the **Find a Plugin** box, then click **Install** on the card that appears.
   FPP only loads plugins from a URL there when its user interface level is set to Developer
   (FPP Settings → UI); set it back afterwards if you like.
2. Open **Content Setup → Request Recorder**.
3. Paste a GitHub token and click **Save**, then **Test**. It should end with `TEST PASSED`.

### The token

GitHub → Settings → Developer settings → Personal access tokens → **Fine-grained tokens** → Generate new token.

- Repository access: **Only select repositories → rockyridgelights**
- Permissions: **Contents → Read and write**
- Expiration: after the season ends

The token is saved only on the FPP (`/home/fpp/media/config/rrl-recorder.json`, readable by FPP only). Never commit it.

## How it works

- Starts in the background when FPP starts (`scripts/postStart.sh`) and restarts after plugin updates.
- Checks Remote Falcon every minute in the afternoon and evening, every 5 minutes otherwise.
- While Viewer Control is on, checks every 15 seconds. Each song that newly appears in the queue counts as a request,
  and each song that starts counts as a play.
- Saves to GitHub at most every 10 minutes, and once more 20 minutes after Viewer Control turns off.
- Counts are kept per show night (the night rolls over at 6 AM Eastern) and per month.

Log: `/home/fpp/media/logs/rrl-recorder.log` (also shown on the plugin page).
Status: `/home/fpp/media/plugindata/rrl-recorder-status.json`.

## Owner song picker

Content Setup → **Owner Song Picker** (or `http://<fpp>/plugin.php?plugin=fpp-plugin-rrl-recorder&page=picker.php&nopage=1`,
bookmarked on your phone on home Wi-Fi). Songs requested here go into the normal Remote Falcon line, but the
recorder doesn't count them: each one is noted in `plugindata/rrl-owner.json`, and when the Remote Falcon plugin
plays that song (within 3 hours), the recorder skips it.
