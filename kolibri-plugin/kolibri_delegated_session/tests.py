from importlib import import_module

from django.conf import settings
from django.core.cache import caches
from django.test import override_settings
from django.urls import reverse
from django.utils import timezone
from rest_framework.test import APIClient
from rest_framework.test import APITestCase

from kolibri.core.auth.models import Classroom
from kolibri.core.auth.models import Facility
from kolibri.core.auth.models import FacilityUser
from kolibri.core.device.models import DevicePermissions
from kolibri.core.device.utils import provision_device

from .api import MAX_IDLE_SECONDS

PASSWORD = "a-password-only-the-test-knows"


class DelegatedSessionTest(APITestCase):
    databases = "__all__"

    @classmethod
    def setUpTestData(cls):
        # Kolibri caches the provisioned state on disk, across test runs.
        for cache in caches.all():
            cache.clear()
        provision_device()
        cls.facility = Facility.objects.create(name="Sunrise")
        cls.other_facility = Facility.objects.create(name="Elsewhere")
        cls.superuser = cls._user("device-admin", cls.facility)
        DevicePermissions.objects.create(user=cls.superuser, is_superuser=True)
        cls.admin = cls._user("facility-admin", cls.facility)
        cls.facility.add_admin(cls.admin)
        cls.coach = cls._user("coach", cls.facility)
        cls.classroom = Classroom.objects.create(name="Grade 1", parent=cls.facility)
        cls.classroom.add_coach(cls.coach)
        cls.learner = cls._user("first-learner", cls.facility)
        cls.other_learner = cls._user("other-learner", cls.facility)
        cls.foreign_learner = cls._user("foreign-learner", cls.other_facility)

    @staticmethod
    def _user(username, facility):
        user = FacilityUser(username=username, facility=facility)
        user.set_password(PASSWORD)
        user.save()
        return user

    def _login(self, user, client=None):
        (client or self.client).login(
            username=user.username, password=PASSWORD, facility=user.facility
        )

    def _post(self, body):
        return self.client.post(
            reverse("kolibri:kolibri_delegated_session:delegated_session"),
            body,
            format="json",
        )

    def _mint(self, caller, target):
        if caller is not None:
            self._login(caller)
        return self._post({"user": target.id})

    def _whoami(self, minted):
        browser = APIClient()
        browser.cookies[minted["session"]["cookie"]] = minted["session"]["value"]
        return browser.put(reverse("kolibri:core:session-detail", args=["current"]))

    def test_a_facility_admin_gets_a_session_that_is_the_learner(self):
        response = self._mint(self.admin, self.learner)

        self.assertEqual(response.status_code, 201)
        self.assertEqual(response.data["user_id"], self.learner.id)
        session = self._whoami(response.data).data
        self.assertEqual(session["user_id"], self.learner.id)
        self.assertEqual(session["kind"], ["learner"])

    def test_a_device_superuser_may_delegate_too(self):
        self.assertEqual(self._mint(self.superuser, self.learner).status_code, 201)

    def test_the_admin_keeps_their_own_session(self):
        self._mint(self.admin, self.learner)

        current = self.client.put(
            reverse("kolibri:core:session-detail", args=["current"])
        )
        self.assertEqual(current.data["user_id"], self.admin.id)

    def test_the_minted_session_can_log_progress_with_its_csrf_token(self):
        minted = self._mint(self.admin, self.learner).data
        browser = APIClient(enforce_csrf_checks=True)
        browser.cookies[minted["session"]["cookie"]] = minted["session"]["value"]
        browser.cookies[minted["csrf"]["cookie"]] = minted["csrf"]["token"]

        response = browser.put(
            reverse("kolibri:core:session-detail", args=["current"]),
            {"active": True},
            format="json",
            HTTP_X_CSRFTOKEN=minted["csrf"]["token"],
        )

        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.data["user_id"], self.learner.id)

    def test_the_request_needs_the_admins_csrf_token(self):
        browser = APIClient(enforce_csrf_checks=True)
        self._login(self.admin, browser)

        response = browser.post(
            reverse("kolibri:kolibri_delegated_session:delegated_session"),
            {"user": self.learner.id},
            format="json",
        )

        self.assertEqual(response.status_code, 403)

    def test_signing_out_ends_the_minted_session_and_not_the_admins(self):
        minted = self._mint(self.admin, self.learner).data
        browser = APIClient()
        browser.cookies[minted["session"]["cookie"]] = minted["session"]["value"]

        browser.delete(reverse("kolibri:core:session-detail", args=["current"]))

        self.assertIsNone(self._whoami(minted).data["user_id"])
        self.assertEqual(self._post({"user": self.learner.id}).status_code, 201)

    def test_the_response_is_not_cached(self):
        response = self._mint(self.admin, self.learner)

        self.assertIn("no-store", response["Cache-Control"])

    def test_the_session_expires_even_where_the_device_has_no_time_limit(self):
        with override_settings(SESSION_COOKIE_AGE=52560000):
            minted = self._mint(self.admin, self.learner).data

        store = import_module(settings.SESSION_ENGINE).SessionStore
        session = store(minted["session"]["value"])
        self.assertEqual(session.get_expiry_age(), MAX_IDLE_SECONDS)

    def test_every_session_is_logged_without_names_or_the_session_key(self):
        with self.assertLogs("kolibri_delegated_session", "INFO") as logs:
            minted = self._mint(self.admin, self.learner).data

        line = "\n".join(logs.output)
        self.assertIn(self.admin.id, line)
        self.assertIn(self.learner.id, line)
        self.assertNotIn(self.learner.username, line)
        self.assertNotIn(minted["session"]["value"], line)

    def test_nobody_else_may_delegate(self):
        response = self._mint(None, self.learner)
        self.assertEqual(response.status_code, 403)
        self.assertEqual(response.data[0]["id"], "NOT_AUTHENTICATED")
        for caller in (self.coach, self.other_learner):
            self.client.logout()
            response = self._mint(caller, self.learner)
            self.assertEqual(response.status_code, 403)
            self.assertEqual(response.data[0]["id"], "PERMISSION_DENIED")

    def test_an_admin_cannot_see_a_learner_of_another_facility(self):
        foreign = self._mint(self.admin, self.foreign_learner)
        unknown = self._post({"user": "0" * 32})

        self.assertEqual(foreign.status_code, 404)
        self.assertEqual(foreign.data, unknown.data)

    def test_a_device_superuser_reaches_every_facility(self):
        response = self._mint(self.superuser, self.foreign_learner)

        self.assertEqual(response.status_code, 201)

    def test_a_session_is_only_minted_for_a_learner(self):
        DevicePermissions.objects.create(
            user=self.other_learner, is_superuser=False, can_manage_content=True
        )
        for target in (self.coach, self.admin, self.superuser, self.other_learner):
            response = self._mint(self.superuser, target)
            self.assertEqual(response.status_code, 403)
            self.assertEqual(response.data[0]["id"], "TARGET_IS_NOT_A_LEARNER")

    def test_a_learner_whose_device_permissions_were_withdrawn_is_a_learner(self):
        DevicePermissions.objects.create(
            user=self.learner, is_superuser=False, can_manage_content=False
        )

        self.assertEqual(self._mint(self.admin, self.learner).status_code, 201)

    def test_a_deleted_learner_is_not_found(self):
        if not hasattr(FacilityUser, "soft_deleted_objects"):
            self.skipTest("This Kolibri has no soft-deleted users")
        self.learner.date_deleted = timezone.now()
        self.learner.save()

        self.assertEqual(self._mint(self.admin, self.learner).status_code, 404)

    def test_a_malformed_request_is_refused(self):
        self._login(self.admin)
        for body in ({}, {"user": None}, {"user": "not-an-id"}, {"user": ["x"]}, [1]):
            self.assertEqual(self._post(body).status_code, 400, body)
