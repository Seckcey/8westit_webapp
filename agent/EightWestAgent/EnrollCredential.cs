using System;
using System.Security.Cryptography;
using System.Text;

namespace EightWest.Agent
{
    internal static class EnrollCredential
    {
        internal static string Fingerprint(string credential)
        {
            var bytes = Encoding.UTF8.GetBytes("milepost/enroll-credential/v1\0" + credential.ToLowerInvariant());
            using (var sha = SHA256.Create())
                return BitConverter.ToString(sha.ComputeHash(bytes), 0, 16).Replace("-", "").ToLowerInvariant();
        }

        internal static bool IsPending(AgentState state, string slot) =>
            !string.IsNullOrEmpty(state.PendingEnrollFingerprint) && EnrollKeyGuard.IsRealKey(slot)
            && Fingerprint(slot) == state.PendingEnrollFingerprint;

        internal static string PreviousFor(AgentState state, string slot)
        {
            if (IsPending(state, slot)) return state.PreviousEnrollKey;
            if (EnrollKeyGuard.IsRealKey(slot)) return slot;
            return EnrollKeyGuard.IsRealKey(state.LastGoodEnrollKey) ? state.LastGoodEnrollKey : "";
        }

        internal static bool OfferUsable(string offer, string slot)
        {
            var current = EnrollToken.Parse(slot);
            if (current == null || offer == null || EnrollToken.Parse(offer) != offer || current == offer) return false;
            return offer.StartsWith(current.Substring(0, current.IndexOf('-') + 1), StringComparison.Ordinal);
        }

        internal enum Outcome { Accepted, Refused, Transient }

        internal static Outcome Classify(int httpStatus, bool tokenReturned)
        {
            if (httpStatus == 200) return tokenReturned ? Outcome.Accepted : Outcome.Refused;
            return httpStatus == 400 || httpStatus == 403 || httpStatus == 410 ? Outcome.Refused : Outcome.Transient;
        }

        internal static string Begin(AgentState state, IInstallIntakeKey key, string credential, bool fromOffer,
            DateTime nowUtc, double jitter01)
        {
            lock (InstallFunnel.RegistryGate)
                return Begin(state, key, key.Read(EnrollKeyGuard.ValueName), credential, fromOffer, nowUtc, jitter01);
        }

        // Caller holds RegistryGate from reading this slot through the final registry write.
        internal static string Begin(AgentState state, IInstallIntakeKey key, string slot, string credential,
            bool fromOffer, DateTime nowUtc, double jitter01)
        {
            lock (AgentState.FileGate)
            {
                var fingerprint = Fingerprint(credential);
                var old = (state.PreviousEnrollKey, state.PendingEnrollFingerprint, state.TokenRotationNextAttemptUtc,
                    state.TokenRotationRefusals, state.EnrollStopUntilUtc, state.EnrollStopFingerprint);
                // A second installer can restart between saving its journal and replacing the
                // first pending slot. Retrying that same instruction must keep the saved original.
                if (fingerprint != state.PendingEnrollFingerprint || !EnrollKeyGuard.IsRealKey(state.PreviousEnrollKey))
                    state.PreviousEnrollKey = PreviousFor(state, slot);
                state.PendingEnrollFingerprint = fingerprint;
                state.TokenRotationNextAttemptUtc = (nowUtc + Worker.FirstRotationDelay(jitter01)).ToString("o");
                state.TokenRotationRefusals = 0;
                state.EnrollStopUntilUtc = state.EnrollStopFingerprint = "";
                try { state.Save(); }
                catch
                {
                    (state.PreviousEnrollKey, state.PendingEnrollFingerprint, state.TokenRotationNextAttemptUtc,
                        state.TokenRotationRefusals, state.EnrollStopUntilUtc, state.EnrollStopFingerprint) = old;
                    return "deferred";
                }

                try
                {
                    if (fromOffer) key.Write("InstallReported", 63);
                    key.Write(EnrollKeyGuard.ValueName, credential);
                }
                catch
                {
                    // If the slot write took effect, an installer still needs its journal.
                    // An interrupted offer is forgotten only after the original slot is back.
                    try
                    {
                        var installed = key.Read(EnrollKeyGuard.ValueName) == credential;
                        if (fromOffer && installed) key.Write(EnrollKeyGuard.ValueName, slot);
                        if (fromOffer || !installed)
                        {
                            state.PreviousEnrollKey = fromOffer ? "" : old.PreviousEnrollKey;
                            state.PendingEnrollFingerprint = fromOffer ? "" : old.PendingEnrollFingerprint;
                            state.Save();
                        }
                    }
                    catch { /* The durable journal is reconciled against the slot on startup. */ }
                    throw;
                }
                if (!fromOffer) InstallIntake.FinishIntake(key, true);
                return "pending";
            }
        }

        internal static bool Restore(AgentState state, IInstallIntakeKey key)
        {
            lock (InstallFunnel.RegistryGate)
            {
                try
                {
                    if (!EnrollKeyGuard.IsRealKey(state.PreviousEnrollKey) || !IsPending(state, key.Read(EnrollKeyGuard.ValueName)))
                        return false;
                    key.Write("InstallReported", 63);
                    key.Write(EnrollKeyGuard.ValueName, state.PreviousEnrollKey);
                    return true;
                }
                catch { return false; }
            }
        }
    }
}
