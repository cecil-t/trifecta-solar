Draw the panels on the satellite view. Made for a computer screen, not a phone.

## Drawing

- The map starts at the opportunity's map point. A new layout looks up Google's roof faces once; **Roof data** asks again (each lookup costs an API call).
- **Draw array (A):** drag a box and it fills with the build sheet's module at its catalog size, with the panel and row gaps. Started on a roof face, it lines up with that face and takes its tilt.
- Set the **Tilt** before judging the fit: on a steep roof the panels look shorter from above. Tilt is in degrees; the arrows step a whole degree, and typing a pitch like 6/12 converts it.
- **Select (V):** move, turn, flip, duplicate or delete an array, and set its name, mount (roof, ground, tracker), module, shading and height. Names must be unique.
- **Lowest edge (ft):** how high the array's lowest edge sits above the ground (a tracker's center). It decides how much the trees shade it, so measure or estimate it. Defaults: roof 10 ft, ground 3 ft, tracker 12 ft.
- **Add / remove panels (P)** and **Measure (M).** Measurements read along the slope, rounded down to the inch: yellow ones are stretched by the slope, blue ones are flat.
- Ctrl+Z and Ctrl+Y undo and redo. Right-drag pans with any tool. **Fit** zooms to the arrays. **Hide labels (L)** clears the array names off a busy roof; this browser remembers the choice.
- More under **Tips and shortcuts** in the side panel.

## Trees

- **Add tree (T),** then click the map. Drag a tree to move it; drag its side handles to stretch it east-west or north-south (Shift keeps it round).
- On the right, set **Deciduous** or **Evergreen**, its height (arrows step 5 ft) and its width. **Duplicate (Ctrl+D)** copies the selected tree; Delete removes it.
- Deciduous trees are modeled as a rounded crown from about a third of their height to the top, bare in the winter months and still blocking part of the sun (by default November through March and 75%, set on [Sales rates](/presales/rates#production)). Evergreens are full near the ground, tapering to a rounded point, and shade all year.
- **Saving** works out each array's yearly shading from the trees, hour by hour. It shows on the array as "Trees X% (modeled) + typed Y%", on top of the system losses (14% by default), which don't count shading.

## Shadows

- **Shadows** shows where the trees' shade falls at the **Winter solstice** (the worst case), an **Equinox** or the **Summer solstice**, at any time of day. Times are standard time all year.
- Gray on the ground is the shadow at ground level. On an array, a dashed white line marks where the shadow falls on the panels at their height and tilt. A tracker is shown turned to face the sun, as the yearly calculation turns it.
- Dark panels are shaded: the middle of their lower, middle or upper third is in shade. **Panels** counts them.
- It is a picture of one moment. The yearly percentages come from saving.

## Proposal view

Frames what the proposal's aerial picture shows. Move and zoom the map under the dashed frame, then **Save proposal view**. **Automatic view** goes back to framing on the arrays.

## What saving does

The layout becomes the master. The build sheet's arrays and module quantities are set from the drawing and it reprices, with each array's tree shading. Each array's area and perimeter (for critter guard) show on the build sheet.
