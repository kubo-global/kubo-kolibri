"""
One endpoint: a signed-in facility admin (or device superuser) asks for a
session that belongs to a learner of their facility.

It exists for server-side integrations that embed Kolibri content behind their
own login. Such an integration already knows who the learner is; without this
endpoint it can only reach a learner session by knowing the learner's password.
"""

import logging
import time
from importlib import import_module

from django.conf import settings
from django.contrib.auth import login
from django.http import HttpRequest
from django.middleware.csrf import get_token
from django.utils.decorators import method_decorator
from django.views.decorators.cache import never_cache
from rest_framework import serializers
from rest_framework import status
from rest_framework.exceptions import NotFound
from rest_framework.exceptions import PermissionDenied
from rest_framework.permissions import BasePermission
from rest_framework.permissions import IsAuthenticated
from rest_framework.response import Response
from rest_framework.views import APIView

from kolibri.core.auth.constants import role_kinds
from kolibri.core.auth.models import FacilityUser

logger = logging.getLogger(__name__)

# The longest a minted session stays valid without a request that renews it.
# This is Kolibri's own default. Kolibri 0.20 lets a device turn the limit off
# (AUTO_LOGOUT_TIME = 0), which suits a personal device but not a session that
# is handed to a shared classroom browser.
MAX_IDLE_SECONDS = 1200


class IsFacilityAdmin(BasePermission):
    """
    An admin of their own facility, or a device superuser.
    """

    def has_permission(self, request, view):
        return request.user.has_role_for_collection(
            role_kinds.ADMIN, request.user.facility
        )


class DelegatedSessionSerializer(serializers.Serializer):
    user = serializers.UUIDField()


@method_decorator(never_cache, name="dispatch")
class DelegatedSessionView(APIView):
    permission_classes = [IsAuthenticated, IsFacilityAdmin]

    def post(self, request):
        serializer = DelegatedSessionSerializer(data=request.data)
        serializer.is_valid(raise_exception=True)
        learner = _get_learner(request.user, serializer.validated_data["user"].hex)

        learner_request = _fresh_request(request)
        login(learner_request, learner, backend=settings.AUTHENTICATION_BACKENDS[0])
        session = learner_request.session
        session["last_session_request"] = int(time.time())
        if settings.SESSION_COOKIE_AGE > MAX_IDLE_SECONDS:
            session.set_expiry(MAX_IDLE_SECONDS)
        session.save()

        logger.info(
            "Delegated session: admin %s opened a session for learner %s",
            request.user.id,
            learner.id,
        )

        return Response(
            {
                "user_id": learner.id,
                "facility": learner.facility_id,
                "session": {
                    "cookie": settings.SESSION_COOKIE_NAME,
                    "value": session.session_key,
                },
                "csrf": {
                    "cookie": settings.CSRF_COOKIE_NAME,
                    "token": get_token(learner_request),
                },
            },
            status=status.HTTP_201_CREATED,
        )


def _get_learner(caller, user_id):
    user = FacilityUser.objects.filter(id=user_id).first()
    # A user of another facility is reported like one that does not exist, so
    # that an admin cannot probe facilities that are not theirs.
    if user is None or not caller.has_role_for_collection(
        role_kinds.ADMIN, user.facility
    ):
        raise NotFound()

    # The session must never carry more rights than a learner has. Device
    # permissions count too: a user without any role can still be a superuser,
    # or be allowed to manage the content of the device.
    if user.is_superuser or user.can_manage_content or user.roles.exists():
        logger.warning(
            "Delegated session: refused admin %s, user %s is not just a learner",
            caller.id,
            user.id,
        )
        raise PermissionDenied(code="target_is_not_a_learner")
    return user


def _fresh_request(request):
    """
    A request with a new, empty session. Logging the learner in on the caller's
    own request would replace the admin's session with the learner's.
    """
    fresh = HttpRequest()
    fresh.META = {
        key: request.META[key]
        for key in ("REMOTE_ADDR", "SERVER_NAME", "SERVER_PORT", "HTTP_USER_AGENT")
        if key in request.META
    }
    fresh.session = import_module(settings.SESSION_ENGINE).SessionStore()
    return fresh
