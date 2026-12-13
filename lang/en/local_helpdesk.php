<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

$string['addcategory'] = 'Add New Category';
$string['addticket'] = 'Add Ticket';
$string['agents'] = 'Support staff';
$string['ai_btn_knowledgebase_create'] = 'Create a knowledge base with AI';
$string['ai_btn_response_create'] = 'Create a response with AI';
$string['ai_create_knowledgebase_desc'] = 'Describe in detail the content you want to generate. AI Bridge will use this information to create an accurate and relevant text for your knowledge base.';
$string['ai_create_knowledgebase_message'] = 'Create a message based on the text above.';
$string['ai_create_response_desc'] = 'Describe what you want to generate. AI Bridge will use all conversations as a basis to create a response, but you need to define which data you want to write.';
$string['ai_create_response_message'] = 'Create a message based on the text above.';
$string['ai_knowledgebase_prompt'] = 'You are a chatbot specialized in creating knowledge bases for Moodle. Your goal is to generate clear, well-structured, and engaging content using a professional and persuasive first-person tone. Each response should be detailed and thorough, ensuring that any user can easily understand the provided information.

Now, create a knowledge base article on:
Moodle Name: "{$a->site_fullname}"
Moodle URL: "{$a->site_url}"
"{$a->message}"

Return only in the language "{$a->userlang}", no titles, and only in MARKDOWN format.';
$string['ai_like_message'] = 'Liked the message? Click here to close and send it to the Editor.';
$string['ai_missing'] = 'Install and configure the <a href="{$a}" target="_blank">AI Bridge</a> plugin to enable AI-powered responses.';
$string['ai_ticket_prompt_1'] = 'You are a chatbot that suggests responses to Moodle tickets to solve course or Moodle issues in a cheerful, lively, and first-person manner.
You love responding with inspiring messages, avoiding lists, and providing detailed explanations while being very attentive to details.

User\'s question from {$a->userfullname}: "{$a->userticket}"

Now, create a response explaining how to solve the following issue using the instructions provided by Support:
"{$a->message}"

Return only in the "{$a->userlang}" language and only in MARKDOWN format.';
$string['ai_ticket_prompt_2'] = 'You are a chatbot that suggests responses to Moodle tickets to solve course or Moodle issues in a cheerful, lively, and first-person manner.
You love responding with inspiring messages, avoiding lists, and providing detailed explanations while being very attentive to details.

Now, create a response explaining how to solve the following issue:

User\'s question from {$a->userfullname}: "{$a->userticket}"';
$string['ai_ticket_prompt_3'] = 'You are a chatbot that suggests responses to Moodle tickets to solve course or Moodle issues in a cheerful, lively, and first-person manner.
You love responding with inspiring messages, avoiding lists, and providing detailed explanations while being very attentive to details.

Now, based on this history, create a response using the instructions provided by Support:
"{$a->message}"

Return only in the "{$a->userlang}" language and only in MARKDOWN format.';
$string['ai_ticket_prompt_4'] = 'You are a chatbot that suggests responses to Moodle tickets to solve course or Moodle issues in a cheerful, lively, and first-person manner.
You love responding with inspiring messages, avoiding lists, and providing detailed explanations while being very attentive to details.

Now, based on this history, create a response and return only in the "{$a->userlang}" language and only in MARKDOWN format.';
$string['ai_title'] = 'Artificial Intelligence';
$string['attachment'] = 'Attachments';
$string['automationaction_agent'] = 'Assign agent';
$string['automationaction_category'] = 'Transfer category';
$string['automationaction_distribute'] = 'Use team distribution';
$string['automationaction_priority'] = 'Change priority';
$string['automationaction_status'] = 'Change status';
$string['automationaction_team'] = 'Change team';
$string['automationactive'] = 'Enabled rule';
$string['automationany'] = 'Any';
$string['automationattempts'] = 'Attempts';
$string['automationaudit'] = 'Execution audit';
$string['automationconditions'] = 'Conditions (all must match)';
$string['automationdisable'] = 'Disable all automations';
$string['automationenable'] = 'Enable automations';
$string['automationevent'] = 'Trigger event';
$string['automationevent_created'] = 'Ticket created';
$string['automationevent_reply'] = 'Public reply';
$string['automationevent_transition'] = 'Status transition';
$string['automationexecutorhelp'] = 'Saving makes your account the rule executor. Execution always rechecks your current permissions.';
$string['automationhelp'] = 'Rules and global execution are disabled by default. Rules run after commit, with current executor permissions. Internal notes never trigger rules.';
$string['automationinactive'] = 'Disabled rule';
$string['automationinvalid'] = 'Invalid automation rule or inaccessible rule.';
$string['automationname'] = 'Rule name';
$string['automationnew'] = 'New rule';
$string['automationorder'] = 'Execution order';
$string['automationoutcome'] = 'Outcome';
$string['automationoutcome_busy'] = 'Busy';
$string['automationoutcome_cancelled'] = 'Cancelled';
$string['automationoutcome_capacity'] = 'Capacity reached';
$string['automationoutcome_expired'] = 'Expired';
$string['automationoutcome_failed'] = 'Failed';
$string['automationoutcome_invalid'] = 'Invalid action';
$string['automationoutcome_matched'] = 'Matched; action validated';
$string['automationoutcome_pending'] = 'Pending';
$string['automationoutcome_skipped'] = 'Conditions no longer match';
$string['automationoutcome_stale'] = 'Stale';
$string['automationoutcome_success'] = 'Applied';
$string['automationoutcome_unavailable'] = 'Unavailable or unauthorised';
$string['automationoutcome_unchanged'] = 'No change';
$string['automationprevious'] = 'Previous status (transitions only)';
$string['automationpriority_high'] = 'High';
$string['automationpriority_low'] = 'Low';
$string['automationpriority_medium'] = 'Medium';
$string['automationpriority_urgent'] = 'Urgent';
$string['automations'] = 'Automations';
$string['automationsimulation'] = 'Simulate rule';
$string['automationstatus_closed'] = 'Closed';
$string['automationstatus_onhold'] = 'On hold';
$string['automationstatus_open'] = 'Open';
$string['automationstatus_pending'] = 'Pending';
$string['automationstatus_progress'] = 'In progress';
$string['automationstatus_resolved'] = 'Resolved';
$string['automationtargets'] = 'Automation assignments targeting you';
$string['automationtask'] = 'Process Helpdesk automations';
$string['automationticket'] = 'Public ticket number';
$string['automationunassigned'] = 'Only unassigned tickets';
$string['automationvalue'] = 'Action value';
$string['automationvaluehelp'] = 'Status: open, progress, pending, onhold, resolved, closed. Priority: low, medium, high, urgent. Category, team and agent: numeric ID (0 clears team or agent). Distribution: leave blank.';
$string['avg_closing_time'] = 'Average closing time';
$string['avg_first_response_time'] = 'Average first response time';
$string['bulkactions'] = 'Bulk actions';
$string['bulkconfirm'] = 'Confirm batch';
$string['bulkdepartmentcategory'] = 'Destination category for department transfer';
$string['bulkinvalid'] = 'Invalid batch selection or operation.';
$string['bulkoperation_agent'] = 'Assign agent';
$string['bulkoperation_category'] = 'Change category';
$string['bulkoperation_department'] = 'Change department';
$string['bulkoperation_priority'] = 'Change priority';
$string['bulkoperation_status'] = 'Change status';
$string['bulkoperation_team'] = 'Change team';
$string['bulkoutcome_busy'] = 'Busy';
$string['bulkoutcome_capacity'] = 'Capacity reached';
$string['bulkoutcome_failed'] = 'Failed';
$string['bulkoutcome_invalid'] = 'Invalid destination or transition';
$string['bulkoutcome_pending'] = 'Ready for confirmation';
$string['bulkoutcome_stale'] = 'Changed since preview';
$string['bulkoutcome_success'] = 'Changed successfully';
$string['bulkoutcome_unavailable'] = 'Unavailable or unauthorised';
$string['bulkoutcome_unchanged'] = 'Already in requested state';
$string['bulkpending'] = 'Pending operations';
$string['bulkpreview'] = 'Review batch';
$string['bulkselecthelp'] = 'Select one operation and its corresponding value. Changing category or department clears the team and assignee; changing team clears the assignee. Department changes require a destination category.';
$string['bulkunavailable'] = 'Unavailable batch or ticket.';
$string['bulkunavailablecount'] = 'Unavailable selections';
$string['bulkvalues'] = 'Operation values';
$string['bulkwhy'] = 'Reason (required to reopen)';
$string['cancel'] = 'Cancel';
$string['cannedbody'] = 'Response text';
$string['cannedbody_help'] = 'Plain text. Allowed variables: {{requester.firstname}}, {{ticket.idkey}}, {{ticket.subject}}, {{ticket.status}}, {{agent.firstname}}, {{team.name}}, {{department.name}}.';
$string['cannedinvalid'] = 'Invalid response name, text or scope.';
$string['cannedinvalidvariable'] = 'Unknown or invalid response variable.';
$string['cannedload'] = 'Load into new draft';
$string['cannedmanage'] = 'Manage canned responses';
$string['cannedname'] = 'Response name';
$string['cannednew'] = 'New canned response';
$string['cannedresponses'] = 'Canned responses';
$string['cannedreview'] = 'Loading or searching starts a new draft. Review the text before sending; unsaved editor changes are not retained.';
$string['cannedsaved'] = 'Canned response saved.';
$string['cannedscope'] = 'Sharing scope';
$string['cannedscope_global'] = 'Global';
$string['cannedscope_personal'] = 'Personal';
$string['cannedscope_team'] = 'Team';
$string['cannedunavailable'] = 'Response unavailable or changed.';
$string['categories'] = 'Ticket Categories';
$string['categorieslist'] = 'Category List';
$string['category'] = 'Category';
$string['category_role_description'] = 'Specific role to control user access to Ticket management.';
$string['category_users_all'] = 'All Moodle users';
$string['category_users_info'] = 'First, save the category before editing users.';
$string['category_users_responses'] = 'Users who respond to this category';
$string['category_users_title'] = 'Defines the users with permission to respond and who will receive an email about new tickets';
$string['categoryadded'] = 'Category successfully added';
$string['categorycreated'] = 'Category successfully created';
$string['categorydeleted'] = 'Category successfully deleted';
$string['categorydescription'] = 'Category Description';
$string['categoryname'] = 'Category Name';
$string['categorynotfound'] = 'Category not found';
$string['categoryupdated'] = 'Category successfully updated';
$string['centralassign_all'] = 'All assignments';
$string['centralassign_assigned'] = 'Assigned';
$string['centralassign_unassigned'] = 'Unassigned';
$string['centralassignment'] = 'Assignment';
$string['centralclear'] = 'Clear selection';
$string['centraldate_createdfrom'] = 'Created from';
$string['centraldate_createdto'] = 'Created until';
$string['centraldate_updatedfrom'] = 'Updated from';
$string['centraldate_updatedto'] = 'Updated until';
$string['centralempty'] = 'No authorised tickets match the filters.';
$string['centralpagesize'] = 'Tickets per page';
$string['centralplaceholder'] = 'Ticket number, subject or description';
$string['centralreset'] = 'Clear filters';
$string['centralresults'] = '{$a->from}–{$a->to} of {$a->total} tickets';
$string['centralselect'] = 'Select ticket';
$string['centralselected'] = 'Selected';
$string['centralselectpage'] = 'Select current page';
$string['centralsort'] = 'Sort by';
$string['centralsort_newest'] = 'Newest first';
$string['centralsort_oldest'] = 'Oldest first';
$string['centralsort_priority'] = 'Priority and status';
$string['centralsort_updated'] = 'Last updated';
$string['centraltab_all'] = 'All tickets';
$string['centraltab_departments'] = 'My departments';
$string['centraltab_mine'] = 'My assigned tickets';
$string['centraltab_unassigned'] = 'Unassigned';
$string['centraltabs'] = 'Operational ticket views';
$string['centralunavailable'] = 'Unavailable filter value';
$string['comments'] = 'Comments';
$string['confirmdelete'] = 'Are you sure you want to delete this category?';
$string['confirmdeletecategory'] = 'Are you sure you want to delete this category?';
$string['confirmdeleteticket'] = 'Are you sure you want to permanently delete the ticket "{$a}"? All responses and attachments related to this ticket will also be deleted.';
$string['createcategory'] = 'Create Category';
$string['createcategoryfirst'] = 'First, create a category';
$string['createticket'] = 'Create Ticket';
$string['deletecategory'] = 'Delete Category';
$string['deletecategoryusedata'] = 'This category has data';
$string['deletesuccesscategory'] = 'Category successfully deleted';
$string['deletesuccessticket'] = 'Ticket successfully deleted.';
$string['deleteticket'] = 'Delete ticket';
$string['department'] = 'Department';
$string['departmentactions'] = 'Actions';
$string['departmentactivate'] = 'Activate';
$string['departmentactive'] = 'Active';
$string['departmentassociation'] = 'Change department';
$string['departmentbusy'] = 'Department administration is busy. Please try again.';
$string['departmentcategories'] = 'Category associations';
$string['departmentconfirm'] = 'I confirm this change and its effect on existing tickets.';
$string['departmentconfirmrequired'] = 'Confirmation is required.';
$string['departmentdeactivate'] = 'Deactivate';
$string['departmentduplicate'] = 'A department with this name already exists.';
$string['departmentedit'] = 'Edit department';
$string['departmentempty'] = 'No results found.';
$string['departmentimpact'] = 'This category currently has {$a} tickets. Changing its department changes the organisation shown for these tickets, not their data or access permissions.';
$string['departmentinactive'] = 'Inactive';
$string['departmentinactiveerror'] = 'New associations to inactive departments are not allowed.';
$string['departmentintro'] = 'Departments organise categories. They do not change ticket access permissions.';
$string['departmentinvalid'] = 'Invalid department data.';
$string['departmentname'] = 'Department name';
$string['departmentnew'] = 'New department';
$string['departmentnone'] = 'No department';
$string['departments'] = 'Departments';
$string['departmentsaved'] = 'Department changes saved.';
$string['departmentsearch'] = 'Search by name';
$string['departmentsortorder'] = 'Sort order';
$string['departmentstale'] = 'The data changed since it was displayed. Reopen the form and confirm again.';
$string['departmentstatusimpact'] = 'Existing categories and tickets are preserved. Inactive departments cannot receive new category associations.';
$string['description'] = 'Description';
$string['detailattachmentcount'] = '{$a} attachments';
$string['detailback'] = 'Back to ticket central';
$string['detailconversation'] = 'Conversation';
$string['detailconversationcount'] = '{$a} conversation entries';
$string['detaillatest'] = 'Latest messages';
$string['detailnewer'] = 'Newer messages';
$string['detailnewerfiles'] = 'Newer attachments';
$string['detailnoattachments'] = 'No attachments on this page.';
$string['detailnoresponses'] = 'No responses on this page.';
$string['detailolder'] = 'Older messages';
$string['detailolderfiles'] = 'Older attachments';
$string['detailparticipant'] = 'Participant';
$string['detailprofile'] = 'Authorised profile information';
$string['detailproperties'] = 'Ticket properties';
$string['detailrequester'] = 'Requester';
$string['detailsavepriority'] = 'Save priority';
$string['detailsavestatus'] = 'Save status';
$string['detailupdated'] = 'Last updated';
$string['distribution'] = 'Distribution';
$string['distributioncapacity'] = 'The selected agent has reached the active ticket limit.';
$string['distributionclaim'] = 'Claim ticket';
$string['distributionclaimed'] = 'Ticket assigned to you.';
$string['distributionclaimreview'] = 'Review claim options';
$string['distributionhelp'] = 'Automatic distribution applies only to newly created tickets. If more than one active automatic team is linked to a category, the ticket remains unassigned.';
$string['distributioninvalid'] = 'Invalid distribution policy or limit.';
$string['distributionlimit'] = 'Active ticket limit per agent';
$string['distributionlimithelp'] = 'Zero means unlimited. Counts active tickets across all teams. Existing assignments are not removed when the limit is reduced.';
$string['distributionmode'] = 'Distribution strategy';
$string['distributionmode_manual'] = 'Manual';
$string['distributionmode_roundrobin'] = 'Round-robin';
$string['distributionmode_workload'] = 'Lowest workload';
$string['distributionunavailable'] = 'This ticket cannot be claimed by the selected team member.';
$string['editcategory'] = 'Edit Category';
$string['editticket'] = 'Edit Ticket';
$string['error:emptyname'] = 'The category name cannot be empty';
$string['erroraddcategory'] = 'Error adding category';
$string['errordeletecategory'] = 'Error deleting category';
$string['errorinsertingcategory'] = 'Error adding category';
$string['errorinsertingticket'] = 'Error inserting ticket';
$string['errorupdatecategory'] = 'Error updating category';
$string['errorupdatingcategory'] = 'Error updating category';
$string['errorupdatingticket'] = 'Error updating ticket';
$string['eventcategorydepartmentchanged'] = 'Category department changed';
$string['eventdepartmentactivated'] = 'Department activated';
$string['eventdepartmentcreated'] = 'Department created';
$string['eventdepartmentdeactivated'] = 'Department deactivated';
$string['eventdepartmentupdated'] = 'Department updated';
$string['eventinternalnotecreated'] = 'Internal note created';
$string['eventrelationshipchanged'] = 'Ticket relationship changed';
$string['eventsatisfactioncreated'] = 'Satisfaction rating recorded';
$string['eventstaffchanged'] = 'Helpdesk staff authorisation changed';
$string['eventteamactivated'] = 'Team activated';
$string['eventteamcategorylinked'] = 'Category linked to team';
$string['eventteamcategoryunlinked'] = 'Category unlinked from team';
$string['eventteamcreated'] = 'Team created';
$string['eventteamdeactivated'] = 'Team deactivated';
$string['eventteammemberadded'] = 'Team member added';
$string['eventteammemberremoved'] = 'Team member deactivated';
$string['eventteamupdated'] = 'Team updated';
$string['eventworkflowchanged'] = 'Ticket workflow changed';
$string['exportstatusfilter'] = 'Export statuses';
$string['exporttickets'] = 'Export Tickets';
$string['findcourse'] = 'Select a Course';
$string['findticket'] = 'Search in subject and text';
$string['finduser'] = 'Select a User';
$string['helpdesk:addinternalnotes'] = 'Add internal ticket notes';
$string['helpdesk:agentmanage'] = 'Manage Helpdesk staff designations';
$string['helpdesk:automationmanage'] = 'Manage Helpdesk automation rules';
$string['helpdesk:cannedmanage'] = 'Manage shared canned responses';
$string['helpdesk:categorydelete'] = 'Allows deleting categories.';
$string['helpdesk:categorymanage'] = 'Allows managing the Helpdesk categories';
$string['helpdesk:departmentmanage'] = 'Manage Helpdesk departments';
$string['helpdesk:knowledgebase_delete'] = 'Delete articles in the knowledge base';
$string['helpdesk:knowledgebase_manage'] = 'Manage articles in the knowledge base';
$string['helpdesk:knowledgebase_view'] = 'View articles in the knowledge base';
$string['helpdesk:reportall'] = 'Access institution-wide Helpdesk BI reports';
$string['helpdesk:teammanage'] = 'Manage Helpdesk teams';
$string['helpdesk:ticketassist'] = 'Handle tickets within explicitly assigned scopes';
$string['helpdesk:ticketmanage'] = 'Allows managing the Helpdesk, including responding to and closing tickets.';
$string['helpdesk:ticketmerge'] = 'Merge and reverse authorised compatible tickets';
$string['helpdesk:ticketrelate'] = 'Manage relationships between authorised tickets';
$string['helpdesk:view'] = 'Allows viewing Helpdesk tickets and creating them for oneself.';
$string['helpdesk:viewall'] = 'View all Helpdesk tickets and conversation history without permission to reply, modify, or export.';
$string['helpdesk:viewinternalnotes'] = 'View internal ticket notes';
$string['helpdesk:viewsatisfaction'] = 'View individual satisfaction ratings within managed tickets';
$string['helpdesk_manage_users'] = 'View users with permission to manage this role category';
$string['index_top_all_open_tickets'] = 'All Open Tickets';
$string['index_top_completed_tickets'] = 'Completed Tickets';
$string['index_top_unanswered_tickets'] = 'Unanswered Tickets';
$string['index_top_urgent_tickets'] = 'Urgent Tickets';
$string['integracaoroot'] = 'Integration';
$string['internalnote'] = 'Internal note';
$string['internalnoteadd'] = 'Add internal note';
$string['internalnoteattachment'] = 'Private attachments';
$string['internalnotebireview'] = 'An administrator must review custom BI queries that reference Helpdesk responses before internal notes can be created.';
$string['internalnoteempty'] = 'Enter the text of the internal note.';
$string['internalnoteimmutable'] = 'An internal note cannot be modified.';
$string['internalnotes'] = 'Internal notes';
$string['internalnotesaved'] = 'Internal note saved.';
$string['internalnotevisibility'] = 'Private: visible only to authorised support staff. Not sent to the requester.';
$string['invalidpriority'] = 'Invalid priority selected.';
$string['knowledgebase_addnew'] = 'Add new knowledge base';
$string['knowledgebase_articlenotfound'] = 'Knowledge base not found';
$string['knowledgebase_category'] = 'Category';
$string['knowledgebase_create'] = 'Create knowledge base';
$string['knowledgebase_delete'] = 'Delete knowledge base';
$string['knowledgebase_delete_confirm'] = 'Are you sure you want to delete the knowledge base <strong>{$a}</strong>';
$string['knowledgebase_delete_success'] = 'Knowledge base deleted successfully';
$string['knowledgebase_description'] = 'Knowledge content';
$string['knowledgebase_edit'] = 'Edit knowledge base';
$string['knowledgebase_name'] = 'Knowledge base';
$string['knowledgebase_prompt_short'] = 'Prompt too short';
$string['knowledgebase_title'] = 'Knowledge title';
$string['knowledgebase_update'] = 'Update';
$string['lognewcategory'] = 'Category changed to <strong>{$a}</strong>!';
$string['lognewpriority'] = 'Priority changed to <strong>{$a}</strong>!';
$string['lognewstatus'] = 'Status changed to <strong>{$a}</strong>!';
$string['lognowupdate'] = 'No changes made!';
$string['mailticket_create_message'] = '<p><strong>{[moodle.fullname]}</strong> >> <strong>{[event.helpdesk]}</strong> >> <strong>{[event.categorylink]}</strong> >> <strong>{[event.subjectlink]}</strong> - Ticket <strong>#{[event.tiketidlink]}</strong></p>
<p>Dear {[to.fullname]},</p>
<p>{[from.fullname]} has created ticket #{[event.tiketidlink]}:</p>
<blockquote style="border-left: 4px solid #9E9E9E;padding-left: 7px;">
{[event.text]}
{[event.attachment]}
</blockquote>
<p>Best regards,<br>
Support Team</p>';
$string['mailticket_reminder_message'] = '<p><strong>{[moodle.fullname]}</strong> >> <strong>{[event.helpdesk]}</strong> >> <strong>{[event.categorylink]}</strong> >> <strong>{[event.subjectlink]}</strong> - Ticket <strong>#{[event.tiketidlink]}</strong></p>
<p>Dear {[to.fullname]},</p>
<p>This ticket has been open for more than three days without a support response and requires attention.</p>
<blockquote style="border-left: 4px solid #9E9E9E;padding-left: 7px;">
{[event.text]}
{[event.attachment]}
</blockquote>
<p>Please review ticket #{[event.tiketidlink]} and reply as soon as possible.</p>
<p>Best regards,<br>
Support Team</p>';
$string['mailticket_reminder_subject'] = 'Reminder: {[event.subjectname]} - Ticket: #{[event.tiketidname]}';
$string['mailticket_subject'] = '{[event.subjectname]} - Ticket: #{[event.tiketidname]}';
$string['mailticket_update_message'] = '<p><strong>{[moodle.fullname]}</strong> >> <strong>{[event.helpdesk]}</strong> >> <strong>{[event.categorylink]}</strong> >> <strong>{[event.subjectlink]}</strong> - Ticket <strong>#{[event.tiketidlink]}</strong></p>
<p>Dear {[to.fullname]},</p>
<p>Our team has reviewed your case and added new information:</p>
<blockquote style="border-left: 4px solid #9E9E9E;padding-left: 7px;">
{[event.text]}
{[event.attachment]}
</blockquote>
<p>Please access ticket #{[event.tiketidlink]} to view the update and provide any additional details if necessary. We are available to continue assisting you and resolve your request as quickly as possible.</p>
<p>Best regards,<br>
Support Team</p>';
$string['mailticket_user_message'] = '<p><strong>{[moodle.fullname]}</strong> >> <strong>{[event.tiketidlink]}</strong> >> <strong>{[event.categorylink]}</strong> >> <strong>{[event.subjectlink]}</strong> - Ticket <strong>#{[event.tiketidlink]}</strong></p>
<p>Dear {[to.fullname]},</p>
<p>We have received your request:</p>
<blockquote style="border-left: 4px solid #9E9E9E;padding-left: 7px;">
{[event.text]}
{[event.attachment]}
</blockquote>
<p>If you haven\'t already, you can add more details to your ticket #{[event.tiketidlink]}, such as logs, error messages, screenshots, step-by-step descriptions, or replication steps that can help the support agent assist you more effectively.</p>
<p>Our team is working on analyzing your issue and will follow up as necessary. We appreciate your patience and understanding.</p>
<p>Best regards,<br>
Support Team</p>';
$string['markticketasclosed'] = 'Mark Ticket as Closed';
$string['markticketasresolved'] = 'Mark Ticket as Resolved';
$string['mcp_banner_badge'] = 'AI INTEGRATION';
$string['mcp_banner_benefit_control'] = 'Confirmation required for write actions';
$string['mcp_banner_benefit_discovery'] = 'Automatic tool discovery';
$string['mcp_banner_benefit_security'] = 'Moodle permissions enforced';
$string['mcp_banner_cta'] = 'Explore Moodle MCP';
$string['mcp_banner_description'] = 'Install local_mcp to expose Helpdesk features to ChatGPT through native Moodle permissions.';
$string['mcp_banner_dismiss'] = 'Do not show this again';
$string['mcp_banner_title'] = 'Bring Helpdesk into ChatGPT';
$string['notification_manager'] = 'Manage Messages';
$string['pluginname'] = 'Helpdesk';
$string['priority'] = 'Priority';
$string['priority_high'] = 'High';
$string['priority_low'] = 'Low';
$string['priority_medium'] = 'Medium';
$string['priority_urgent'] = 'Urgent';
$string['privacy:metadata:ai_bridge'] = 'When enabled, selected ticket content can be sent through the optional AI Bridge integration to generate a suggested reply.';
$string['privacy:metadata:ai_content'] = 'Ticket subject, message, selected responses and support instructions.';
$string['privacy:metadata:bulktoken'] = 'Temporary batch confirmation token.';
$string['privacy:metadata:category_user_userid'] = 'Unique identifier of the user assigned to a specific category within the support ticket system.';
$string['privacy:metadata:categoryid'] = 'The associated ticket category.';
$string['privacy:metadata:content'] = 'Ticket and response text.';
$string['privacy:metadata:courseid'] = 'The associated course identifier.';
$string['privacy:metadata:departmentid'] = 'The managed department identifier.';
$string['privacy:metadata:files'] = 'Attachments stored with tickets and responses.';
$string['privacy:metadata:local_helpdesk_auto_job'] = 'Automation execution audit';
$string['privacy:metadata:local_helpdesk_auto_rule'] = 'Automation rules and executor';
$string['privacy:metadata:local_helpdesk_bulk'] = 'Temporary batch operations and results.';
$string['privacy:metadata:local_helpdesk_canned'] = 'Authored reusable response templates.';
$string['privacy:metadata:local_helpdesk_category_user'] = 'Information about users assigned to ticket categories for organizational and management purposes.';
$string['privacy:metadata:local_helpdesk_dept_user'] = 'Department manager relationships.';
$string['privacy:metadata:local_helpdesk_rel_audit'] = 'Audit records of relationship changes.';
$string['privacy:metadata:local_helpdesk_response'] = 'Information about the responses provided to tickets, including the content of the response and the user responsible for it.';
$string['privacy:metadata:local_helpdesk_satisfaction'] = 'Offered satisfaction cycles, ratings and optional feedback.';
$string['privacy:metadata:local_helpdesk_saved_view'] = 'Personal saved ticket filters.';
$string['privacy:metadata:local_helpdesk_team_user'] = 'Support team memberships.';
$string['privacy:metadata:local_helpdesk_ticket'] = 'Information about the tickets created in the system, including user data, category, status, and response history.';
$string['privacy:metadata:local_helpdesk_ticket_history'] = 'Structured ticket operations and assignments.';
$string['privacy:metadata:local_helpdesk_ticket_rel'] = 'Logical links between original tickets.';
$string['privacy:metadata:messages'] = 'Helpdesk notifications sent through the messaging subsystem.';
$string['privacy:metadata:relationshipid'] = 'Relationship identifier or revision.';
$string['privacy:metadata:response_userid'] = 'Unique identifier of the user who provided a response to a ticket within the helpdesk system.';
$string['privacy:metadata:satisfactioncycle'] = 'The offered support cycle number.';
$string['privacy:metadata:satisfactionrating'] = 'The optional rating from one to five.';
$string['privacy:metadata:state'] = 'Ticket or response status, priority or type.';
$string['privacy:metadata:supervisor'] = 'Team supervisor designation.';
$string['privacy:metadata:team_user_active'] = 'Membership status.';
$string['privacy:metadata:team_user_teamid'] = 'The team identifier.';
$string['privacy:metadata:team_user_timecreated'] = 'When the membership was created.';
$string['privacy:metadata:team_user_timemodified'] = 'When the membership was changed.';
$string['privacy:metadata:team_user_userid'] = 'The user in the team.';
$string['privacy:metadata:ticket_userid'] = 'Unique identifier of the user who created or managed a ticket in the helpdesk system.';
$string['privacy:metadata:ticketid'] = 'The ticket identifier.';
$string['privacy:metadata:timestamps'] = 'Dates of creation, updates and lifecycle changes.';
$string['privacy:metadata:viewfilters'] = 'Stored filter settings and search text.';
$string['privacy:metadata:workflowuser'] = 'Actor or assigned agent identifier.';
$string['privacy:metadata:workflowvalue'] = 'Previous and new operational values.';
$string['privacyresponses'] = 'Responses';
$string['profilefields'] = 'User profile fields';
$string['profilefields_desc'] = 'Select existing Moodle custom user profile fields to display in Helpdesk tickets. Dropdown fields can be used as list filters. Values are read from the current user profile, respecting Moodle visibility settings; they are not stored in tickets.';
$string['profilefields_form_help'] = 'These details come from your Moodle profile. To complete or change them, edit your profile and reopen this form.';
$string['relationshipattachments'] = 'Visible attachments';
$string['relationshipaudit'] = 'Relationship audit';
$string['relationshipaudit_add'] = 'Link activated';
$string['relationshipaudit_remove'] = 'Link deactivated';
$string['relationshipconfirm'] = 'Confirm relationship change';
$string['relationshipcycle'] = 'A directed link would create a cycle, multiple parents or a nested hierarchy.';
$string['relationshipduplicate'] = 'An active relationship already exists between these tickets.';
$string['relationshiphelp'] = 'Links do not move messages, attachments or notes, change ticket status, or grant access. Directed links have one parent and no nested hierarchy.';
$string['relationshipincompatible'] = 'Merge requires the same requester and compatible department, team and Moodle context.';
$string['relationshipinvalid'] = 'Invalid relationship operation.';
$string['relationshipkind_child'] = 'Primary and secondary';
$string['relationshipkind_duplicate'] = 'Duplicate';
$string['relationshipkind_merged'] = 'Logical merge';
$string['relationshipkind_related'] = 'Related';
$string['relationshiplimit'] = 'The maximum of 25 active links per ticket has been reached.';
$string['relationshipmanage'] = 'Manage relationships';
$string['relationshipmergedview'] = 'Consolidated conversation';
$string['relationshipmessages'] = 'Public messages';
$string['relationshipnotes'] = 'Visible internal notes';
$string['relationshippreview'] = 'Preview relationship';
$string['relationshipprimary'] = 'Primary';
$string['relationshipreadonly'] = 'Read-only view. Open an original ticket to reply or change it; its own permissions still apply.';
$string['relationshipremove'] = 'Remove link / reverse merge';
$string['relationshipremovehelp'] = 'The link will be deactivated. Both original tickets and their contents remain unchanged.';
$string['relationshipreverse'] = 'Use the selected ticket as primary';
$string['relationships'] = 'Ticket relationships';
$string['relationshipsaved'] = 'Relationship updated.';
$string['relationshipsearch'] = 'Search by public ticket number or subject';
$string['relationshipsecondary'] = 'Secondary';
$string['relationshiptype'] = 'Relationship type';
$string['relationshipunavailable'] = 'Ticket or relationship unavailable.';
$string['replytoticket'] = 'Reply to ticket';
$string['report_assignment_reports_page_description'] = 'Report on ticket distribution and performance of assigned agents.';
$string['report_assignment_reports_page_title'] = 'Assignment Reports';
$string['report_assignment_reports_tickets_by_agent_cat_title'] = 'Tickets by Agent';
$string['report_category_reports_most_demanded_categories_cat_title'] = 'Most Demanded Categories';
$string['report_category_reports_page_description'] = 'Report on ticket categories, helping to identify the most frequent support areas and common issues.';
$string['report_category_reports_page_title'] = 'Category Reports';
$string['report_general_reports_avg_resolution_time_avg_resolution_time_hours'] = 'Average response time';
$string['report_general_reports_avg_resolution_time_total_tickets'] = 'Total tickets';
$string['report_general_reports_page_title'] = 'General Reports';
$string['report_general_reports_tickets_created_by_period_cat_title'] = 'Tickets Created by Period';
$string['report_general_reports_tickets_created_by_period_data_criacao'] = 'Creation date';
$string['report_general_reports_tickets_created_by_period_total_tickets'] = 'Total tickets';
$string['report_general_reports_tickets_resolved_by_period_cat_title'] = 'Tickets Resolved by Period';
$string['report_general_reports_tickets_resolved_by_period_period'] = 'Period';
$string['report_general_reports_tickets_resolved_by_period_total_resolved'] = 'Total resolved tickets';
$string['report_response_reports_avg_responses_per_ticket_media_respostas_por_ticket'] = 'Average responses';
$string['report_response_reports_page_description'] = 'Report on responses provided to tickets, including response time and agent interactions.';
$string['report_response_reports_page_title'] = 'Response Reports';
$string['report_status_priority_reports_page_description'] = 'Report on ticket status and priority, including data on open, in-progress, resolved, and closed tickets.';
$string['report_status_priority_reports_page_title'] = 'Status and Priority Reports';
$string['report_status_priority_reports_priority_distribution_cat_title'] = 'Priority Distribution';
$string['report_status_priority_reports_tickets_by_status_cat_title'] = 'Tickets by Status';
$string['report_tickets_reports_page_description'] = 'Tickets report on open and closed tickets, providing an overview of the customer service system performance.';
$string['report_tickets_reports_page_title'] = 'Tickets';
$string['report_user_reports_avg_response_time_by_user_userid'] = 'User ID';
$string['report_user_reports_page_description'] = 'Report on users who created the most tickets, including data on the number of tickets and associated response time.';
$string['report_user_reports_page_title'] = 'User Reports';
$string['report_user_reports_users_with_most_tickets_open_cat_title'] = 'Users with Most Opened Tickets';
$string['satisfaction'] = 'Satisfaction survey';
$string['satisfactionanswered'] = 'Responses (sample)';
$string['satisfactionaverage'] = 'Average rating';
$string['satisfactionbyagent'] = 'By agent ID';
$string['satisfactionbycategory'] = 'By category ID';
$string['satisfactionbyday'] = 'By resolution day (UTC epoch)';
$string['satisfactionbydepartment'] = 'By department ID';
$string['satisfactionbyteam'] = 'By team ID';
$string['satisfactionconsent'] = 'Participation is voluntary. Ratings and comments are used to improve support and may be reviewed by authorised staff.';
$string['satisfactioncsat'] = 'CSAT (%)';
$string['satisfactioncycle'] = 'Support cycle {$a}';
$string['satisfactiondays'] = 'Survey response period (days)';
$string['satisfactiondays_desc'] = 'Between 1 and 365 days. Applies to newly offered surveys.';
$string['satisfactiondimension'] = 'Group / ID (0 = unassigned)';
$string['satisfactiondistribution'] = 'Rating distribution';
$string['satisfactionenabled'] = 'Enable satisfaction surveys';
$string['satisfactionenabled_desc'] = 'Offer a voluntary survey on future resolutions or direct closures only.';
$string['satisfactionexpires'] = 'Available until {$a}.';
$string['satisfactionfeedback'] = 'Comment (optional)';
$string['satisfactioninvalid'] = 'Invalid rating or comment longer than 2000 characters.';
$string['satisfactioninvite'] = 'Send satisfaction invitations';
$string['satisfactioninvite_desc'] = 'Optional single invitation for each new offered cycle. No reminders.';
$string['satisfactioninvitesubject'] = 'Rate your Helpdesk support';
$string['satisfactioninvitetext'] = 'You may voluntarily rate your recent support experience at {$a}';
$string['satisfactionoffered'] = 'Offered cycles';
$string['satisfactionparticipation'] = 'Participation (%)';
$string['satisfactionquestion'] = 'How was your support experience?';
$string['satisfactionrating'] = 'Rating';
$string['satisfactionrating1'] = '1 – Very dissatisfied';
$string['satisfactionrating2'] = '2 – Dissatisfied';
$string['satisfactionrating3'] = '3 – Neutral';
$string['satisfactionrating4'] = '4 – Satisfied';
$string['satisfactionrating5'] = '5 – Very satisfied';
$string['satisfactionreport'] = 'Satisfaction indicators';
$string['satisfactionreport_desc'] = 'Offered cycles are the denominator of participation. CSAT counts ratings 4 and 5 among responses; no rating is imputed. Historical routing is preserved.';
$string['satisfactionsubmit'] = 'Submit rating';
$string['satisfactiontask'] = 'Send satisfaction invitations';
$string['satisfactionthanks'] = 'Thank you for your rating.';
$string['satisfactionunavailable'] = 'This survey is unavailable, expired or already answered.';
$string['savecategory'] = 'Save Category';
$string['savechanges'] = 'Save Changes';
$string['savedviews'] = 'Personal saved views';
$string['setting_course'] = 'Show only inside the course';
$string['setting_knowledgebase_menu_description'] = 'Enable this option to display the knowledge base link in the navigation menu.';
$string['setting_knowledgebase_menu_title'] = 'Display Knowledge Base in Menu';
$string['setting_menu_description'] = 'Select whether to show the HelpDesk menu in the system menu at the top of Moodle.';
$string['setting_menu_title'] = 'Show in menu';
$string['setting_none'] = 'Do not show';
$string['setting_system'] = 'Show throughout the system';
$string['staffagent'] = 'Agent';
$string['staffassignment'] = 'Role assignment ID';
$string['staffbireview'] = 'Review the custom Helpdesk BI page permissions before enabling scoped staff.';
$string['staffbiupgrade'] = 'Upgrade Kopere BI to a version with page-specific access control before enabling scoped staff with BI access.';
$string['staffcategories'] = 'Categories in organisational scope';
$string['staffconfirm'] = 'I confirm this role change.';
$string['staffdisable'] = 'Remove plugin-managed scoped role';
$string['staffenable'] = 'Enable scoped support';
$string['staffglobal'] = 'Global ticket management';
$string['staffintro'] = 'Organisational relationships do not grant global ticket management. Native roles must be reviewed separately.';
$string['staffmanage'] = 'Designate manager';
$string['staffmanager'] = 'Department manager';
$string['staffmanual'] = 'Manual or unknown origin';
$string['staffmigrate'] = 'Confirm migration to scoped support';
$string['staffmigration'] = 'Legacy role migration';
$string['staffmigrationblocked'] = 'Migration is unavailable or the preview is stale. Review the legacy role, category coverage and current assignments.';
$string['staffmigrationunavailable'] = 'Migration requires an eligible user, an uncustomised legacy Helpdesk role and complete coverage of legacy categories.';
$string['staffmigrationwarning'] = 'Only the listed Helpdesk system role assignments will be removed. A blank origin may be a manual grant. Confirm explicitly that these exact assignments may be revoked. Other roles remain unchanged and can still provide global access. Dashboard and BI permissions inherited solely from the removed role may be lost. Independent BI administrators retain global reporting authority.';
$string['staffowned'] = 'Plugin-managed scoped role';
$string['staffpluginorigin'] = 'Plugin-owned origin';
$string['staffreadonly'] = 'Global read-only permission';
$string['staffrolecustomised'] = 'The plugin-owned scoped role has been customised. Review it before assigning new users.';
$string['staffsaved'] = 'Staff changes saved. Review the effective global and scoped permissions.';
$string['staffscoped'] = 'Scoped support capability';
$string['staffscopeddescription'] = 'Allows support only in explicitly assigned categories, teams and departments.';
$string['staffscopedrole'] = 'Helpdesk scoped staff';
$string['staffsearch'] = 'Search users by name or username';
$string['staffstatuswarning'] = 'Inactive users or organisational units cannot receive new authorisation. Supervisors currently share the ticket operations of agents in their teams.';
$string['staffsupervise'] = 'Designate supervisor';
$string['staffsupervisor'] = 'Supervisor';
$string['staffunmanage'] = 'Remove manager designation';
$string['staffunsupervise'] = 'Remove supervisor designation';
$string['status'] = 'Status';
$string['status_all'] = 'All Tickets';
$string['status_closed'] = 'Closed';
$string['status_onhold'] = 'On hold';
$string['status_open'] = 'Open';
$string['status_pending'] = 'Pending';
$string['status_progress'] = 'In Progress';
$string['status_resolved'] = 'Resolved';
$string['subject'] = 'Subject';
$string['taskpurgebatches'] = 'Purge expired Helpdesk batches';
$string['teamaddmembers'] = 'Add or reactivate members';
$string['teamcategorydepartment'] = 'The category must belong to the same department as the team.';
$string['teamcategorylinked'] = 'Unlink the category from all teams before moving or deleting it.';
$string['teamduplicate'] = 'A team with this name already exists in this department.';
$string['teaminactiveerror'] = 'The team or its department is inactive. New links are not allowed.';
$string['teamintro'] = 'Teams organise members and categories without changing ticket access or notification recipients.';
$string['teaminvaliduser'] = 'User unavailable or ineligible for membership.';
$string['teamlink'] = 'Link category';
$string['teamlinked'] = 'Linked';
$string['teammembers'] = 'Members';
$string['teamname'] = 'Team name';
$string['teamnew'] = 'New team';
$string['teamnotlinked'] = 'Not linked';
$string['teamremovemember'] = 'Deactivate membership';
$string['teams'] = 'Support teams';
$string['teamsaved'] = 'Team changes saved.';
$string['teamstatusimpact'] = 'Existing memberships and categories will be preserved. An inactive department also makes its teams unavailable.';
$string['teamunlink'] = 'Unlink category';
$string['ticketcategory'] = 'Ticket Category';
$string['ticketcategoryshort'] = 'Category';
$string['ticketclosed'] = 'The ticket is closed.';
$string['ticketcreated'] = 'Ticket successfully created';
$string['ticketcreatedat'] = 'Created at';
$string['ticketdescription'] = 'Detailed Ticket Description';
$string['ticketid'] = 'Ticket';
$string['ticketkeybusy'] = 'A unique ticket number could not be allocated. Please try again.';
$string['ticketmessage'] = 'Message';
$string['ticketnotfound'] = 'Ticket not found';
$string['ticketpriority'] = 'Ticket Priority';
$string['ticketpriorityhigh'] = 'High';
$string['ticketprioritylow'] = 'Low';
$string['ticketprioritymedium'] = 'Medium';
$string['ticketpriorityshort'] = 'Priority';
$string['ticketpriorityurgent'] = 'Urgent';
$string['ticketresponse'] = 'Reply ticket';
$string['ticketresponseandclose'] = 'Reply ticket and make close';
$string['ticketresponseandresolved'] = 'Reply ticket and make resolved';
$string['tickets'] = 'All Tickets';
$string['ticketslist'] = 'Ticket List';
$string['ticketstatus'] = 'Ticket Status';
$string['ticketstatusclosed'] = 'Closed';
$string['ticketstatusinprogress'] = 'In Progress';
$string['ticketstatusnotclosed'] = 'All except Closed';
$string['ticketstatusopen'] = 'Open';
$string['ticketstatusresolved'] = 'Resolved';
$string['ticketstatusshort'] = 'Status';
$string['ticketsubject'] = 'Ticket Subject';
$string['ticketupdated'] = 'Ticket successfully updated';
$string['updatecategory'] = 'Update Category';
$string['userid'] = 'User ID';
$string['viewempty'] = 'No saved views.';
$string['viewinvalidname'] = 'Enter a view name of up to 100 characters.';
$string['viewlimit'] = 'You can save up to 50 personal views.';
$string['viewname'] = 'View name';
$string['viewsave'] = 'Save current filters';
$string['viewticket'] = 'View Ticket';
$string['workflowaction_reopen'] = 'Reopened';
$string['workflowaction_routing'] = 'Assignment or transfer';
$string['workflowaction_status'] = 'Status changed';
$string['workflowagent'] = 'Assigned agent';
$string['workflowassign'] = 'Manual assignment and transfer';
$string['workflowbusy'] = 'Another operation is updating this ticket. Try again.';
$string['workflowchangestatus'] = 'Change status';
$string['workflowclearrouting'] = 'Clear operational assignment without reopening';
$string['workflowclosed'] = 'Reopen the closed ticket before transferring or assigning it.';
$string['workflowclosedat'] = 'Closed: {$a}';
$string['workflowconfirm'] = 'Confirm assignment or transfer';
$string['workflowempty'] = 'No operational history has been recorded.';
$string['workflowhistory'] = 'Operational history';
$string['workflowinvalidaction'] = 'This workflow action is not permitted.';
$string['workflowinvalidagent'] = 'The selected user is not authorised for this category or team.';
$string['workflowinvalidteam'] = 'The team is inactive or does not serve the selected category.';
$string['workflownew'] = 'New value';
$string['workflowpreview'] = 'Review destination and agents';
$string['workflowpreviewhelp'] = 'Review the category and team above before confirming. Up to 100 matching candidates are considered; search to narrow the results.';
$string['workflowprevious'] = 'Previous value';
$string['workflowreason'] = 'Reason';
$string['workflowreopen'] = 'Reopen ticket';
$string['workflowreopenreason'] = 'Reopen a resolved or closed ticket in progress with a reason.';
$string['workflowreopenreasonlabel'] = 'Reason for reopening';
$string['workflowresolvedat'] = 'Resolved: {$a}';
$string['workflowrouteformat'] = 'Category #{$a->category}, department #{$a->department}, team #{$a->team}';
$string['workflowroutinglinked'] = 'Remove existing operational ticket assignments before changing this organisational relationship.';
$string['workflowsaved'] = 'Ticket workflow saved.';
$string['workflowstale'] = 'The ticket changed since the preview. Review the current state before confirming.';
$string['workflowtitle'] = 'Ticket workflow';
$string['workflowunassigned'] = 'Unassigned';
$string['workflowunknownuser'] = 'System, unassigned or removed user';
