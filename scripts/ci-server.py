#!/usr/bin/env python3
#

#
# CI server that automatically updates the code when
# it is pushed to the Github repository.
#

# Run this application with:
#
# gunicorn ci-server:app -b 0.0.0.0:8081
#
# The environment variable CAPS_CI_SECRET is required, and must match the
# secret configured in the GitHub webhook: unsigned requests are refused.

import hashlib
import hmac
import os
from flask import Flask, abort, request

app = Flask(__name__)

@app.route('/', methods = [ 'POST' ])
def update_caps():
    secret = os.environ.get('CAPS_CI_SECRET', '')
    expected = 'sha256=' + hmac.new(secret.encode(), request.get_data(), hashlib.sha256).hexdigest()
    received = request.headers.get('X-Hub-Signature-256', '')
    if not secret or not hmac.compare_digest(expected.encode(), received.encode()):
        abort(403)

    # Run the update command, and leave it running

    update_caps_bin = os.path.join(
        os.path.dirname(__file__),
        "update-caps"
    )
    os.system("flock /tmp/caps.lock -c '%s' & >> update-caps.log" % update_caps_bin)

    return "Update triggered", 200
