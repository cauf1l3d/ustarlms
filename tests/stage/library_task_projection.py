"""Validate the declared successor tasks before calling an immutable old validator."""
TASK='\\local_ustar\\task\\sync_library_quick_checks'
ROUTE_TASK='\\local_ustar\\task\\reconcile_route_access'
WORKPLACE_TASKS=(r'\local_ustar\task\remind_briefing',r'\local_ustar\task\plan_meetings')

def project(current):
    tasks=current.get('tasks')
    addons=current.get('addons',{})
    successors=(TASK,ROUTE_TASK)
    if addons.get('local_ustar') in ('2026121000','2026121300','2026121500','2026121501','2026122800'):
        successors+=WORKPLACE_TASKS
    elif addons.get('local_ustar')!='2026110200':
        raise ValueError('library_task_fixture')
    if (addons.get('theme_ustar')!='2026110200' or not isinstance(tasks,dict)
            or any(tasks.get(key)!=[0,0] for key in successors)):
        raise ValueError('library_task_fixture')
    return {**current,'tasks':{k:v for k,v in tasks.items() if k not in successors}}
