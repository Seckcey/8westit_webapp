/* Expand only the closed reviewed recipe/state guards. Apply through the exact
 * customer_workspace migration helper under the existing application write freeze.
 * No data rewrite, identity change, dispatch, cleanup or activation occurs here. */
ALTER TABLE customer_device_operations
 DROP CHECK ck_cdo_recipe, DROP CHECK ck_cdo_state, DROP CHECK ck_cdo_step, DROP CHECK ck_cdo_basis,
 ADD CONSTRAINT ck_cdo_recipe CHECK (recipe IN (_ascii'health', _ascii'spooler_restart', _ascii'spooler_verify', _ascii'temp_preview', _ascii'temp_cleanup', _ascii'temp_verify')),
 ADD CONSTRAINT ck_cdo_state CHECK (state IN (_ascii'awaiting_approval', _ascii'authorized', _ascii'queued', _ascii'verifying', _ascii'completed', _ascii'service_verified', _ascii'needs_help', _ascii'cancelled', _ascii'cancel_requested', _ascii'cleanup_verified')),
 ADD CONSTRAINT ck_cdo_step CHECK ((parent_id IS NULL AND step=0 AND recipe NOT IN (_ascii'spooler_verify', _ascii'temp_verify')) OR (parent_id IS NOT NULL AND step IN (1,2) AND recipe IN (_ascii'spooler_verify', _ascii'temp_verify'))),
 ADD CONSTRAINT ck_cdo_basis CHECK ((recipe IN (_ascii'spooler_restart', _ascii'temp_cleanup') AND basis_reference IS NOT NULL) OR (recipe NOT IN (_ascii'spooler_restart', _ascii'temp_cleanup') AND basis_reference IS NULL));
