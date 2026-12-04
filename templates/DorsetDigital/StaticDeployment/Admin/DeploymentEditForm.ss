<% if $IncludeFormTag %><form $FormAttributes data-layout-type="border"><% end_if %>
<div class="toolbar toolbar--north cms-content-header vertical-align-items">
    <div class="cms-content-header-info flexbox-area-grow vertical-align-items">
        <% with $Controller %><% include SilverStripe\\Admin\\CMSBreadcrumbs %><% end_with %>
    </div>
</div>
<div class="panel panel--padded panel--scrollable flexbox-area-grow cms-panel-padded">
    <% if $Message %><p class="alert $AlertType">$Message</p><% end_if %>
    <% if $Actions %>
        <h2>Deploy your website</h2>
        <p>Publish your latest CMS changes to the live website.</p>
        <div class="btn-toolbar mb-4"><% loop $Actions %>$FieldHolder<% end_loop %></div>
    <% end_if %>
    <fieldset><% loop $Fields %>$FieldHolder<% end_loop %></fieldset>
</div>
<% if $IncludeFormTag %></form><% end_if %>
