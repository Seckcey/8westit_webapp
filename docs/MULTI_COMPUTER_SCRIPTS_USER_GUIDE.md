# Run a saved script on several computers

This release is for administrators. A run uses one approved PowerShell or Command Prompt script and computers belonging to one client. It runs with administrator rights on Windows. Mac and Linux computers remain visible as skipped, with an explanation.

## Choose and review

Start from **Scripts and fixes → Fix library → Run on several computers**, select computers in **All computers → Run a saved script**, or choose **Run script on computers** on a client's page. **Scripts and fixes → Script runs** opens earlier runs and offers **Run a script**.

Choose the saved script and client, then select up to 500 computers. Search and the Online/Offline filter narrow the list. **Select matching computers** applies to the visible matches; filtering keeps earlier selections. **Clear selection** clears all of them. Review the selected count before continuing. A mixed-client selection must be split into separate runs.

Choose whether to wait for offline computers or skip those offline when the run is created. The sending deadline can be one hour, four hours, 24 hours or seven days. It limits when work can be sent; already-sent work may start or finish later. You may select one included, compatible computer to try first. The rest wait for you to review the first computer’s result and choose **Run on the remaining computers**. You can send to up to 25 computers at a time, subject to the service's capacity and each computer's other work.

**Review run** shows the version, description, exact script text, hash, approval, selected computers and exclusions. Incompatible computers and offline computers you chose to skip stay in the result list. Review expires after ten minutes. A script, approval or computer-registration change requires a fresh review.

Press the final run button once. If the response is interrupted, retry that same button: an accepted request opens the same run. Starting again from a new review is a separate instruction.

## Read results and control the remaining work

**Sent, waiting for result** means the computer received the job; it does not prove execution started. After six minutes without a result, it becomes **Unknown** and frees a sending slot. The script may still start or finish later. A missing exit code is also unknown. Unknown work is not repeated automatically; late results update the original run.

Each computer shows its result or a reason for waiting, such as another job, a changed script, Stop, changed access or a person's chosen Deny preference. Filter results and open **View output** for the stored text. Output can be copied or downloaded. If output was removed, the retained result remains visible.

**Pause sending** holds remaining work. **Cancel remaining work** prevents only work that has not been sent; already-sent scripts may still finish. Both actions preserve results and history.

Sending initially pauses after three failed or unknown outcomes, or 20% of evaluated outcomes, whichever happens first. An early failure can pause it. After you review the results and resume, the page shows how many new failed or unknown results would pause sending again. Three new unknown results can pause it sooner. Resuming or running on the remaining computers keeps the original deadline. Each computer uses the access and Allow/Deny settings of both the person who started the run and the person who resumed it or chose to run on the rest.

If you tried one computer first, review its displayed result and output, then choose **Run on the remaining computers**. A failed or unknown first result requires the displayed acknowledgment. This also resumes paused sending. Both **Resume remaining computers** and **Run on the remaining computers** ask you to confirm how many computers will receive the script. Choosing **Cancel** in that question sends nothing.

## A changed script

The original run keeps its frozen version. When a newer version holds the remaining work, choose **Use the latest version**. The review shows both exact versions and their approval details. The final action creates a new run for only computers that were never sent the earlier script, and closes that remainder on the original run. Already-sent computers and late results stay with the original version. History links connect both runs.

## History and exports

**Script runs** lists recent runs, with older runs available on subsequent pages. Computer history links a command back to its run for administrators. **Export all results** exports the whole run; a result or search filter changes it to **Export matching results**. CSV timestamps are UTC and exports are audited. Page timestamps use your local timezone where shown as local times.

If sending is disabled, results and cancellation remain available. If a refresh fails, the page keeps the last successful results and offers **Refresh results** and **Reload page**.
